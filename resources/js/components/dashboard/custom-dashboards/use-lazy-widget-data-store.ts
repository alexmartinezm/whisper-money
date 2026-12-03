import { lazy as lazyWidgetData } from '@/actions/App/Http/Controllers/Widgets/WidgetDataController';
import { type UserWidgetDefinition } from '@/types/dashboard';
import { deepFreeze } from '@/widgets/runtime/freeze';
import {
    LazyLoadFailure,
    lazyParamsKey,
    lazyRetryDelay,
    type LazyWidgetDataHost,
    type LazyWidgetDataParams,
} from '@/widgets/sdk/lazy-data';
import { useCallback, useEffect, useMemo, useRef } from 'react';
import {
    callFailureMessage,
    type DashboardRange,
    type WidgetCallAnswer,
} from './use-user-widget-data';

/**
 * The most loads of one widget on their way at once, and the most different
 * ones (call and params) it may ask for per load of the dashboard's data,
 * those that failed included: a widget that calls load() with new params on
 * every render reads this much, not once per render. WidgetSdkReference
 * tells the agent both.
 */
export const MAX_CONCURRENT_LOADS = 4;
export const MAX_PARAM_SETS = 50;

/**
 * The longest a 429's Retry-After holds a load back: the server's lazy
 * limiter counts a minute, so asking again past two never waits for it.
 */
export const MAX_RETRY_AFTER_MS = 120_000;

const NOT_PLACED: LazyWidgetDataHost = Object.freeze({
    load: () => Promise.reject(new Error('The widget is not on this page.')),
});

/** A read the server or the API refused, with what the response said. */
class ReadFailure extends Error {
    constructor(
        message: string,
        readonly throttledFor: number | null = null,
    ) {
        super(message);
    }
}

/** A failed call, kept for its data generation so it is not asked in a loop. */
interface KnownFailure {
    failure: LazyLoadFailure;
    /** Failures in a row, for the backoff. */
    count: number;
}

/**
 * What one widget on the page loaded for its current data generation (its
 * revision, the range, the refresh): a new generation starts empty, and a
 * widget that leaves the page takes its entry with it.
 */
interface WidgetLoads {
    generation: string;
    /** Each call (name and params) on its way or answered. */
    reads: Map<string, Promise<unknown>>;
    /** Each call that failed, until it answers. */
    failures: Map<string, KnownFailure>;
    /** Every call asked for, failed ones included: MAX_PARAM_SETS counts it. */
    asked: Set<string>;
}

function generationOf(
    widgetId: string,
    revision: number,
    range: DashboardRange | undefined,
    refreshToken: number,
): string {
    return JSON.stringify([widgetId, revision, range ?? null, refreshToken]);
}

/**
 * How long a 429 asks the page to wait, from its Retry-After (seconds),
 * within MAX_RETRY_AFTER_MS; the first backoff without one.
 */
function throttledFor(response: Response): number {
    const seconds = Number(response.headers.get('Retry-After') ?? NaN);
    const wait = Number.isFinite(seconds) && seconds > 0 ? seconds * 1000 : 0;

    return Math.min(Math.max(wait, lazyRetryDelay(1)), MAX_RETRY_AFTER_MS);
}

/**
 * One lazy call read through the gateway for the dashboard's range: its
 * body, frozen, or a ReadFailure with the reason the server (params it
 * refused, too many loads) or the API (the call's own answer) gave. `params`
 * is the SDK's copy of what the widget passed (sdk/lazy-data.ts), and
 * `widgetId` the host's own: the request is built from nothing the widget
 * holds. An answer read for another revision than the one on the page (the
 * widget was updated while it loaded) is stale, as the rest of its data
 * would be (widgetAnswers): the module on the page never gets it.
 */
async function read(
    widgetId: string,
    revision: number,
    name: string,
    params: LazyWidgetDataParams,
    range: DashboardRange | undefined,
): Promise<unknown> {
    const query: Record<string, string> = {};

    if (Object.keys(params).length > 0) {
        query.params = JSON.stringify(params);
    }

    if (range) {
        query['range[from]'] = range.from;
        query['range[to]'] = range.to;
    }

    const response = await fetch(
        lazyWidgetData.url(
            { widget: widgetId, key: name },
            { query: Object.keys(query).length > 0 ? query : undefined },
        ),
        { headers: { Accept: 'application/json' } },
    );
    const body = (await response.json().catch(() => null)) as unknown;
    const answer = (response.ok ? body : { status: response.status, body }) as
        | (WidgetCallAnswer & { revision?: unknown })
        | null;

    if (response.ok && answer !== null && answer.revision !== revision) {
        throw new ReadFailure(
            'The widget changed while its data loaded; it loads again once the dashboard draws the new version.',
        );
    }

    if (answer === null || answer.status >= 400) {
        const status = answer?.status ?? response.status;

        // The route's limiter and the gateway's are both the user's.
        throw new ReadFailure(
            callFailureMessage(answer?.body, status),
            status === 429 ? throttledFor(response) : null,
        );
    }

    return deepFreeze(answer.body);
}

/**
 * The lazy data of the user widgets on the dashboard
 * (`useLazyWidgetData()`), read when a widget loads it, for the same range
 * as the rest of their data. The same call with the same params, from any
 * placement of the widget, reuses what is loading or loaded instead of
 * asking again, until the dashboard's data is read anew (another range, a
 * transaction edited from a widget, a new revision): the hosts change then,
 * what the old generation read is dropped, and a widget's next load() reads
 * fresh data. A failed read is kept for that generation: the same call is
 * asked again only from a user action on the widget (`userAsked`) or once
 * its backoff (lazyRetryDelay) is over, and until then fails at once with
 * the same reason. A 429 holds back every load of the page for its
 * Retry-After (the limiter is the user's), a user action included. Past
 * MAX_CONCURRENT_LOADS or MAX_PARAM_SETS a load fails without a request; the
 * server's own limiter caps the rest.
 */
export function useLazyWidgetDataStore(
    definitions: Record<string, UserWidgetDefinition> | undefined,
    {
        range,
        refreshToken = 0,
    }: { range?: DashboardRange; refreshToken?: number } = {},
): (widgetId: string) => LazyWidgetDataHost {
    /** By widget id: only the current generation of each widget on the page. */
    const loads = useRef(new Map<string, WidgetLoads>());
    const inFlight = useRef(new Map<string, number>());
    /** Until when (Date.now()) the server said the page loads too much. */
    const throttledUntil = useRef(0);

    // Drop what an older generation read, and what a widget that left the
    // page read: each answer may hold thousands of rows.
    useEffect(() => {
        for (const [widgetId, entry] of loads.current) {
            const widget = definitions?.[widgetId];

            if (
                widget === undefined ||
                entry.generation !==
                    generationOf(widgetId, widget.revision, range, refreshToken)
            ) {
                loads.current.delete(widgetId);
            }
        }
    }, [definitions, range, refreshToken]);

    const load = useCallback(
        (
            widgetId: string,
            revision: number,
            name: string,
            params: LazyWidgetDataParams,
            userAsked: boolean,
        ): Promise<unknown> => {
            const entry = loadsOf(
                loads.current,
                widgetId,
                generationOf(widgetId, revision, range, refreshToken),
            );
            const call = JSON.stringify([name, lazyParamsKey(params)]);
            const cached = entry.reads.get(call);

            if (cached !== undefined) {
                return cached;
            }

            const running = inFlight.current.get(widgetId) ?? 0;
            const refused = refusal(
                entry,
                call,
                userAsked,
                running,
                throttledUntil.current,
            );

            if (refused !== null) {
                return Promise.reject(refused);
            }

            entry.asked.add(call);
            inFlight.current.set(widgetId, running + 1);

            const reading = read(widgetId, revision, name, params, range).then(
                (body) => {
                    entry.failures.delete(call);

                    return body;
                },
                (error: unknown) => {
                    entry.reads.delete(call);
                    const failure = remember(entry, call, error);

                    if (error instanceof ReadFailure && error.throttledFor) {
                        throttledUntil.current = Math.max(
                            throttledUntil.current,
                            failure.retryAt,
                        );
                    }

                    throw failure;
                },
            );
            entry.reads.set(call, reading);
            reading
                .catch(() => undefined)
                .finally(() => settle(inFlight.current, widgetId));

            return reading;
        },
        [range, refreshToken],
    );

    const hosts = useMemo(
        () =>
            Object.fromEntries(
                Object.values(definitions ?? {}).map(({ id, revision }) => [
                    id,
                    Object.freeze({
                        load: (
                            name: string,
                            params: LazyWidgetDataParams,
                            userAsked?: boolean,
                        ) =>
                            load(
                                id,
                                revision,
                                name,
                                params,
                                userAsked === true,
                            ),
                    }) satisfies LazyWidgetDataHost,
                ]),
            ),
        [definitions, load],
    );

    return useCallback(
        (widgetId: string) => hosts[widgetId] ?? NOT_PLACED,
        [hosts],
    );
}

/** The widget's entry for `generation`: one of an older generation is dropped. */
function loadsOf(
    loads: Map<string, WidgetLoads>,
    widgetId: string,
    generation: string,
): WidgetLoads {
    const existing = loads.get(widgetId);

    if (existing?.generation === generation) {
        return existing;
    }

    const entry: WidgetLoads = {
        generation,
        reads: new Map(),
        failures: new Map(),
        asked: new Set(),
    };
    loads.set(widgetId, entry);

    return entry;
}

/**
 * Why `call` is not asked for now, or null when it may be: the page is
 * throttled, it failed and neither a user action nor the end of its backoff
 * asks again, the widget asked for too many different calls, or too many
 * are on their way.
 */
function refusal(
    entry: WidgetLoads,
    call: string,
    userAsked: boolean,
    running: number,
    throttledUntil: number,
): LazyLoadFailure | null {
    const now = Date.now();
    const known = entry.failures.get(call);

    if (now < throttledUntil) {
        return new LazyLoadFailure(
            `Too many lazy loads: the dashboard asks again in ${Math.ceil((throttledUntil - now) / 1000)} s.`,
            throttledUntil,
        );
    }

    if (known !== undefined && !userAsked && now < known.failure.retryAt) {
        return known.failure;
    }

    if (!entry.asked.has(call) && entry.asked.size >= MAX_PARAM_SETS) {
        return new LazyLoadFailure(
            `The widget already loaded ${MAX_PARAM_SETS} different lazy calls; the dashboard loads more once it reads its data again.`,
            Infinity,
        );
    }

    return running >= MAX_CONCURRENT_LOADS
        ? new LazyLoadFailure(
              `The widget is already loading ${MAX_CONCURRENT_LOADS} lazy calls; this one is asked again from a user action on the widget, or after a few seconds.`,
              now + lazyRetryDelay(1),
          )
        : null;
}

/** Keeps the failure of `call`, with when it may be asked again. */
function remember(
    entry: WidgetLoads,
    call: string,
    error: unknown,
): LazyLoadFailure {
    const count = (entry.failures.get(call)?.count ?? 0) + 1;
    const wait = Math.max(
        lazyRetryDelay(count),
        error instanceof ReadFailure ? (error.throttledFor ?? 0) : 0,
    );
    const failure = new LazyLoadFailure(
        error instanceof Error
            ? error.message
            : 'The lazy data could not be loaded.',
        Date.now() + wait,
    );
    entry.failures.set(call, { failure, count });

    return failure;
}

/** One load of the widget answered: one fewer on its way. */
function settle(inFlight: Map<string, number>, widgetId: string): void {
    const running = (inFlight.get(widgetId) ?? 1) - 1;

    if (running > 0) {
        inFlight.set(widgetId, running);
    } else {
        inFlight.delete(widgetId);
    }
}
