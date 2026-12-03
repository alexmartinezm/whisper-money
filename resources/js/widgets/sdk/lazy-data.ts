import { useMemo, useRef, useState } from 'react';
import { deepFreeze } from '../runtime/freeze';
import { useWidgetSdk } from './context';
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
 * call's body, or rejects with an Error whose message says why. It only ever
 * gets a call name the SDK checked and params the SDK copied.
 */
export interface LazyWidgetDataHost {
    load: (name: string, params: LazyWidgetDataParams) => Promise<unknown>;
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
    /** Null for a load that could not even be asked for: never reused. */
    key: string | null;
    /** A new host (the dashboard read its data anew) loads again. */
    host: LazyWidgetDataHost;
    failed: boolean;
}

/**
 * `useLazyWidgetData(name)`: a data call the manifest marks `lazy`, which
 * the dashboard does not read with the rest. Nothing is read until the
 * widget calls `load()`, from a click (a detail Dialog that opens) or an
 * effect; the host reads it through the server, the widget never touches
 * the network. The same name and params as the load already on its way or
 * answered are not asked for again, so a `load()` from every render reads
 * once; the host caps how many loads of one widget run at once and how many
 * different ones it reads.
 */
export function useLazyWidgetData(name: unknown): LazyWidgetData {
    const host = useWidgetSdk().lazyData ?? NO_LAZY_DATA;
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
                const key =
                    copy === REFUSED
                        ? null
                        : stringifyJson([callName, lazyParamsKey(copy)]);
                const previous = latest.current;

                if (
                    key !== null &&
                    previous?.key === key &&
                    previous.host === host &&
                    !previous.failed
                ) {
                    return;
                }

                const current: LatestLoad = { key, host, failed: false };
                latest.current = current;

                const fail = (message: string) => {
                    if (latest.current !== current) {
                        return;
                    }

                    console.warn(`useLazyWidgetData('${label}'): ${message}`);
                    current.failed = true;
                    setResult({
                        name: label,
                        status: 'error',
                        data: undefined,
                        error: message,
                    });
                };

                if (callName === null || copy === REFUSED) {
                    fail(
                        callName === null
                            ? 'useLazyWidgetData() takes the name of a data call the manifest marks lazy.'
                            : PARAMS_ERROR,
                    );

                    return;
                }

                setResult((shown) => ({
                    name: callName,
                    status: 'loading',
                    data: shown?.name === callName ? shown.data : undefined,
                }));

                let loaded: Promise<unknown>;

                try {
                    loaded = host.load(callName, copy);
                } catch (error) {
                    loaded = Promise.reject(error);
                }

                loaded.then(
                    (data) => {
                        if (latest.current === current) {
                            setResult({
                                name: callName,
                                status: 'success',
                                data: deepFreeze(data),
                            });
                        }
                    },
                    (error: unknown) => fail(messageOf(error)),
                );
            }),
        [host, callName],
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

/** The host's reason: only an Error the host made says why. */
function messageOf(error: unknown): string {
    return error instanceof Error
        ? error.message
        : 'The lazy data could not be loaded.';
}
