import { useMemo, useRef, useState } from 'react';
import { deepFreeze } from '../runtime/freeze';
import { useWidgetSdk } from './context';
import { currentWidgetGesture, type WidgetFrameToken } from './gesture';
import { useWidgetFrame } from './user-gesture';
import { readEntries, readList, REFUSED, type Reader } from './widget-input';

/** One endpoint param a `load()` reads with, as the SDK copied it. */
export type LazyParamValue =
    | string
    | number
    | boolean
    | readonly (string | number)[];

/**
 * The endpoint params a `load()` reads with over the manifest's own: the
 * SDK's own frozen copy of what the widget passed, never the widget's object.
 */
export type LazyWidgetDataParams = Readonly<Record<string, LazyParamValue>>;

/**
 * How the host reads a widget's lazy data calls: the dashboard asks the
 * server's gateway (and keeps what it read until the dashboard's data is
 * read anew), the MCP preview answers what it was handed. It resolves the
 * call's body, or rejects with an Error whose message says why (a
 * LazyLoadFailure when it knows when the call may be asked again). It only
 * ever gets a call name the SDK checked and params the SDK copied.
 *
 * `userAsked` is true when the widget's load() runs inside a live user
 * gesture of its own frame (see gesture.ts): a call that failed is asked
 * again then, instead of answering the known failure until its backoff ends.
 */
export interface LazyWidgetDataHost {
    load: (
        name: string,
        params: LazyWidgetDataParams,
        userAsked?: boolean,
    ) => Promise<unknown>;
}

/**
 * How long a load that failed waits before the same params are asked again
 * without a user action: 10 s after the first failure, 30 s after the
 * second, a minute from then on. WidgetSdkReference tells the agent.
 */
export const LAZY_RETRY_DELAYS_MS: readonly number[] = Object.freeze([
    10_000, 30_000, 60_000,
]);

/** The wait after the `failures`th failure in a row of the same load. */
export function lazyRetryDelay(failures: number): number {
    const index = Math.min(Math.max(failures, 1), LAZY_RETRY_DELAYS_MS.length);

    return LAZY_RETRY_DELAYS_MS[index - 1];
}

/**
 * A failed load, with the time (as Date.now()) before which the same params
 * are not asked again unless the user acts on the widget. The host's own:
 * the SDK only reads its message and `retryAt`.
 */
export class LazyLoadFailure extends Error {
    constructor(
        message: string,
        readonly retryAt: number,
    ) {
        super(message);
        this.name = 'LazyLoadFailure';
    }
}

export type LazyWidgetDataStatus = 'idle' | 'loading' | 'success' | 'error';

export interface LazyWidgetData {
    status: LazyWidgetDataStatus;
    /**
     * The body of the latest load once it answers; the previous one while a
     * new load is on its way; undefined before the first and after an error.
     * Frozen: it is the app's answer, not the widget's to change.
     */
    data: unknown;
    /** Why the latest load failed, with status `error`. */
    error?: string;
    /**
     * Reads the call, with `params` over the manifest's own. Never throws:
     * a failure ends in status `error`. The same params again reuse what is
     * loading or loaded; other params replace it, and the last call wins.
     * The same params as a load that failed keep its error without asking
     * again, until the user acts on the widget or its backoff ends.
     */
    load: (params?: unknown) => void;
}

/** The server's bounds (LoadLazyWidgetDataRequest), checked here first. */
export const MAX_LAZY_PARAMS = 20;
export const MAX_LAZY_PARAM_LENGTH = 255;
export const MAX_LAZY_PARAM_ITEMS = 100;

/** An API parameter name, as the server takes it. */
const PARAM_NAME = /^[A-Za-z_][A-Za-z0-9_]{0,63}$/;

/** A manifest's data key: a JavaScript identifier. */
const CALL_NAME = /^[A-Za-z_$][A-Za-z0-9_$]{0,99}$/;

/** Taken when the SDK loads, before any widget runs. */
const { create, freeze, keys } = Object;
const isArray = Array.isArray;
const isFiniteNumber = Number.isFinite;
const stringifyJson = JSON.stringify;

export const NO_LAZY_DATA: LazyWidgetDataHost = freeze({
    load: () => Promise.reject(new Error('Lazy data cannot be loaded here.')),
});

const PARAMS_ERROR = `load(params) takes a plain object of at most ${MAX_LAZY_PARAMS} endpoint parameters, each a string (up to ${MAX_LAZY_PARAM_LENGTH} characters), a number, a boolean or a list of up to ${MAX_LAZY_PARAM_ITEMS} strings and numbers, e.g. load({ from: "2026-01-01" }).`;

const readText: Reader<string> = (value) =>
    typeof value === 'string' && value.length <= MAX_LAZY_PARAM_LENGTH
        ? value
        : REFUSED;

const readNumber: Reader<number> = (value) =>
    typeof value === 'number' && isFiniteNumber(value) ? value : REFUSED;

const readListItem: Reader<string | number> = (value) =>
    typeof value === 'number' ? readNumber(value) : readText(value);

const readParamValue: Reader<LazyParamValue> = (value) => {
    if (isArray(value)) {
        const items = readList(value, readListItem, MAX_LAZY_PARAM_ITEMS);

        return items === null ? REFUSED : freeze(items);
    }

    return typeof value === 'boolean' ? value : readListItem(value);
};

/**
 * The widget's params read into the SDK's own frozen copy (see
 * widget-input.ts): a plain object read key by key, each value a primitive
 * checked by `typeof` or a flat list of them copied by index. Nothing of the
 * widget's (a getter, a toJSON, a toString) runs, and only the copy reaches
 * the host and the request. REFUSED for anything else.
 */
export function readLazyParams(
    params: unknown,
): LazyWidgetDataParams | typeof REFUSED {
    if (params === undefined) {
        return freeze(create(null));
    }

    const entries = readEntries(params, MAX_LAZY_PARAMS);

    if (entries === null) {
        return REFUSED;
    }

    // No prototype: a param named __proto__ stays a param (and the server
    // refuses it, as no endpoint takes one).
    const copy: Record<string, LazyParamValue> = create(null);

    for (const [name, value] of entries) {
        // Left out, as JSON leaves it out: the manifest's own value stays.
        if (value === undefined) {
            continue;
        }

        const read = readParamValue(value);

        if (!PARAM_NAME.test(name) || read === REFUSED) {
            return REFUSED;
        }

        copy[name] = read;
    }

    return freeze(copy);
}

/** The SDK's copy of `params` as JSON with its keys sorted, so key order never refetches. */
export function lazyParamsKey(params: LazyWidgetDataParams): string {
    return stringifyJson(
        keys(params)
            .sort()
            .map((name) => [name, params[name]]),
    );
}

interface Result {
    /** The call it is the result of: a new name starts idle. */
    name: string;
    status: LazyWidgetDataStatus;
    data: unknown;
    error?: string;
}

/** The load on its way or last settled: only it may set the result. */
interface LatestLoad {
    /**
     * The call and params it read with, or why it could not even be asked
     * for (REFUSED_NAME, REFUSED_PARAMS).
     */
    key: string;
    /** A new host (the dashboard read its data anew) loads again. */
    host: LazyWidgetDataHost;
    failed: boolean;
    /** How many times in a row this key failed with this host. */
    failures: number;
    /** Once failed: before this time (Date.now()) only a user action asks again. */
    retryAt: number;
}

/** The keys of a load() that could not be asked for: never a call's key, a JSON list. */
const REFUSED_NAME = 'refused name';
const REFUSED_PARAMS = 'refused params';

const NAME_ERROR =
    'useLazyWidgetData() takes the name of a data call the manifest marks lazy.';

function loadKey(
    callName: string | null,
    copy: LazyWidgetDataParams | typeof REFUSED,
): string {
    if (callName === null) {
        return REFUSED_NAME;
    }

    return copy === REFUSED
        ? REFUSED_PARAMS
        : stringifyJson([callName, lazyParamsKey(copy)]);
}

/**
 * Whether the same load as `previous` is asked again: never while it is
 * loading or loaded; once it failed, from a user action on the widget or
 * once its backoff is over. Otherwise load() keeps the error on screen and
 * asks nothing, so a widget that loads on every render does not loop.
 */
function asksAgain(previous: LatestLoad, userAsked: boolean): boolean {
    return previous.failed && (userAsked || Date.now() >= previous.retryAt);
}

/** When the same load may be asked again: the host's word, else the backoff. */
function retryAtOf(error: unknown, failures: number): number {
    return error instanceof LazyLoadFailure
        ? error.retryAt
        : Date.now() + lazyRetryDelay(failures);
}

/** The host's answer, or its failure as a rejection: a throw included. */
function askHost(
    host: LazyWidgetDataHost,
    name: string,
    params: LazyWidgetDataParams,
    userAsked: boolean,
): Promise<unknown> {
    try {
        return host.load(name, params, userAsked);
    } catch (error) {
        return Promise.reject(error);
    }
}

/**
 * `useLazyWidgetData(name)`: a data call the manifest marks `lazy`, which
 * the dashboard does not read with the rest. Nothing is read until the
 * widget calls `load()`, from a click (a detail section that opens) or an
 * effect; the host reads it through the server, the widget never touches
 * the network. The same name and params as the load already on its way or
 * answered are not asked for again, so a `load()` from every render reads
 * once; a load that failed is asked again only from a user action on the
 * widget (a gesture of its own frame) or after a backoff that grows, so a
 * `load()` from every render does not retry in a loop either. The host caps
 * how many loads of one widget run at once and how many different ones it
 * reads, failed ones included.
 */
export function useLazyWidgetData(name: unknown): LazyWidgetData {
    const host = useWidgetSdk().lazyData ?? NO_LAZY_DATA;
    const frame = useWidgetFrame();
    const callName =
        typeof name === 'string' && CALL_NAME.test(name) ? name : null;
    const [result, setResult] = useState<Result | null>(null);
    const latest = useRef<LatestLoad | null>(null);

    const load = useMemo(
        () =>
            freeze((params?: unknown): void => {
                const label = callName ?? '';
                const copy =
                    callName === null ? REFUSED : readLazyParams(params);
                const key = loadKey(callName, copy);
                const previous = latest.current;
                const again = previous?.key === key && previous.host === host;
                const userAsked = userActsOn(frame);

                if (again && !asksAgain(previous, userAsked)) {
                    return;
                }

                const current: LatestLoad = {
                    key,
                    host,
                    failed: false,
                    failures: again ? previous.failures : 0,
                    retryAt: 0,
                };
                latest.current = current;

                const fail = (error: unknown) => {
                    if (latest.current !== current) {
                        return;
                    }

                    const message = messageOf(error);
                    console.warn(`useLazyWidgetData('${label}'): ${message}`);
                    current.failed = true;
                    current.failures += 1;
                    current.retryAt = retryAtOf(error, current.failures);
                    setResult({
                        name: label,
                        status: 'error',
                        data: undefined,
                        error: message,
                    });
                };

                if (callName === null || copy === REFUSED) {
                    // The same refusal again changes nothing: never retried
                    // on its own.
                    fail(
                        new LazyLoadFailure(
                            callName === null ? NAME_ERROR : PARAMS_ERROR,
                            Infinity,
                        ),
                    );

                    return;
                }

                setResult((shown) => ({
                    name: callName,
                    status: 'loading',
                    data: shown?.name === callName ? shown.data : undefined,
                }));

                askHost(host, callName, copy, userAsked).then((data) => {
                    if (latest.current === current) {
                        setResult({
                            name: callName,
                            status: 'success',
                            data: deepFreeze(data),
                        });
                    }
                }, fail);
            }),
        [host, frame, callName],
    );

    if (result === null || result.name !== (callName ?? '')) {
        return freeze({ status: 'idle', data: undefined, load });
    }

    return freeze(
        result.error === undefined
            ? { status: result.status, data: result.data, load }
            : {
                  status: result.status,
                  data: result.data,
                  error: result.error,
                  load,
              },
    );
}

/**
 * Whether load() runs inside a user action on this widget: a live gesture
 * of its own frame (none without a frame, as in a test without a host).
 */
function userActsOn(frame: WidgetFrameToken | null): boolean {
    return frame !== null && currentWidgetGesture(frame) !== null;
}

/** The host's reason: only an Error the host made says why. */
function messageOf(error: unknown): string {
    return error instanceof Error
        ? error.message
        : 'The lazy data could not be loaded.';
}
