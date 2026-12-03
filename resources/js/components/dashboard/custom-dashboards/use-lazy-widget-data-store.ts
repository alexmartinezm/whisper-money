import { lazy as lazyWidgetData } from '@/actions/App/Http/Controllers/Widgets/WidgetDataController';
import { type UserWidgetDefinition } from '@/types/dashboard';
import { deepFreeze } from '@/widgets/runtime/freeze';
import {
    lazyParamsKey,
    type LazyWidgetDataHost,
    type LazyWidgetDataParams,
} from '@/widgets/sdk/lazy-data';
import { useCallback, useMemo, useRef } from 'react';
import {
    callFailureMessage,
    type DashboardRange,
    type WidgetCallAnswer,
} from './use-user-widget-data';

/**
 * The most loads of one widget on their way at once, and the most different
 * ones (call and params) it may read per load of the dashboard's data: a
 * widget that calls load() with new params on every render reads this much,
 * not once per render. WidgetSdkReference tells the agent both.
 */
export const MAX_CONCURRENT_LOADS = 4;
export const MAX_PARAM_SETS = 50;

const NOT_PLACED: LazyWidgetDataHost = Object.freeze({
    load: () => Promise.reject(new Error('The widget is not on this page.')),
});

/**
 * One lazy call read through the gateway for the dashboard's range: its
 * body, frozen, or an Error with the reason the server (params it refused,
 * too many loads) or the API (the call's own answer) gave. `params` is the
 * SDK's copy of what the widget passed (sdk/lazy-data.ts), and `widgetId` the
 * host's own: the request is built from nothing the widget holds.
 */
async function read(
    widgetId: string,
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
    const answer = (
        response.ok ? body : { status: response.status, body }
    ) as WidgetCallAnswer | null;

    if (answer === null || answer.status >= 400) {
        throw new Error(
            callFailureMessage(answer?.body, answer?.status ?? response.status),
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
 * and a widget's next load() reads fresh data. A failed read is forgotten,
 * so loading it again retries. Past MAX_CONCURRENT_LOADS or MAX_PARAM_SETS a
 * load fails without a request; the server's own limiter caps the rest.
 */
export function useLazyWidgetDataStore(
    definitions: Record<string, UserWidgetDefinition> | undefined,
    {
        range,
        refreshToken = 0,
    }: { range?: DashboardRange; refreshToken?: number } = {},
): (widgetId: string) => LazyWidgetDataHost {
    const reads = useRef(new Map<string, Promise<unknown>>());
    /** Every call and params a widget asked for, per load of the data. */
    const asked = useRef(new Map<string, Set<string>>());
    const inFlight = useRef(new Map<string, number>());

    const load = useCallback(
        (
            widgetId: string,
            revision: number,
            name: string,
            params: LazyWidgetDataParams,
        ): Promise<unknown> => {
            const generation = JSON.stringify([
                widgetId,
                revision,
                range ?? null,
                refreshToken,
            ]);
            const call = JSON.stringify([name, lazyParamsKey(params)]);
            const key = JSON.stringify([generation, call]);
            const cached = reads.current.get(key);

            if (cached !== undefined) {
                return cached;
            }

            const seen = asked.current.get(generation) ?? new Set<string>();
            const running = inFlight.current.get(widgetId) ?? 0;

            if (!seen.has(call) && seen.size >= MAX_PARAM_SETS) {
                return Promise.reject(
                    new Error(
                        `The widget already loaded ${MAX_PARAM_SETS} different lazy calls; the dashboard loads more once it reads its data again.`,
                    ),
                );
            }

            if (running >= MAX_CONCURRENT_LOADS) {
                return Promise.reject(
                    new Error(
                        `The widget is already loading ${MAX_CONCURRENT_LOADS} lazy calls; load again once one of them answers.`,
                    ),
                );
            }

            seen.add(call);
            asked.current.set(generation, seen);
            inFlight.current.set(widgetId, running + 1);

            const reading = read(widgetId, name, params, range).finally(() =>
                inFlight.current.set(
                    widgetId,
                    (inFlight.current.get(widgetId) ?? 1) - 1,
                ),
            );
            reads.current.set(key, reading);
            reading.catch(() => reads.current.delete(key));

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
                        load: (name: string, params: LazyWidgetDataParams) =>
                            load(id, revision, name, params),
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
