import { useMemo } from 'react';
import { deepFreeze } from '../runtime/freeze';
import { useWidgetSdk } from './context';
import { currentWidgetGesture, type WidgetFrameToken } from './gesture';
import { useWidgetFrame } from './user-gesture';
import {
    isPlainObject,
    readEntries,
    readList,
    REFUSED,
    type Reader,
} from './widget-input';

/** One item a state key holds, or the whole value of a scalar key. */
export type WidgetStateScalar = string | number | boolean;

/**
 * What a state key holds once the SDK has read it: a scalar, a flat list or
 * a flat record of scalars, the host's own frozen copy.
 */
export type WidgetStateValue =
    | WidgetStateScalar
    | readonly WidgetStateScalar[]
    | Readonly<Record<string, WidgetStateScalar>>;

/**
 * The state a widget's manifest declares, as the host hands it over: every
 * declared key with its value (the stored one, else the default), and how to
 * write one. `write` is absent where the widget only reads it: while the
 * dashboard is edited, in the MCP preview, on the demo account.
 */
export interface WidgetStateHost {
    values: Readonly<Record<string, unknown>>;
    /**
     * Draws the value at once and saves it, taking it back (with a toast) if
     * the save fails. `next` gets the latest value, writes of the same click
     * included, and answers the SDK's plain copy of the new one, or undefined
     * when the widget's value was refused. False when it took nothing.
     */
    write?: (
        key: string,
        next: (previous: unknown) => WidgetStateValue | undefined,
    ) => boolean;
}

/** The server's bounds (WidgetStateSchema), checked here before a write is drawn. */
export const MAX_STATE_BYTES = 16_384;
export const MAX_RECORD_KEY_LENGTH = 100;

/** No list or record of scalars fits more items than this in MAX_STATE_BYTES. */
const MAX_STATE_ITEMS = MAX_STATE_BYTES / 2;

/**
 * How much longer than JSON.stringify the server may write a number: PHP
 * writes 1e21 as 1.0e+21, 1e-7 as 1.0e-7 and a 19-digit integer past its
 * int range as 9.876543210987654e+18 (JavaScript writes those digits as
 * they are), at most 3 bytes more. Only numbers that large or that small
 * differ; every other number reads the same on both sides.
 */
export const SERVER_NUMBER_MARGIN = 3;

/** From here up PHP decodes an integer as a float and writes it with an exponent. */
const PHP_INT_LIMIT = 2 ** 63;

/** Below this JavaScript writes a number with an exponent. */
const SMALLEST_FIXED = 1e-6;

/** Taken when the SDK loads, before any widget runs. */
const { defineProperty, freeze, hasOwn, values: valuesOf } = Object;
const isArray = Array.isArray;
const isFiniteNumber = Number.isFinite;
const absolute = Math.abs;
const stringifyJson = JSON.stringify;
const utf8 = new TextEncoder();

/**
 * `useWidgetState(key)`: one state key the widget's manifest declares, like
 * React's `useState` but kept with the widget. `value` is the stored one, or
 * the manifest's default until the user writes it, frozen. `setValue(next)`
 * (or `setValue((previous) => next)`) only works inside a user action on
 * the widget (a click, an SDK control's callback), like `wm.open`, and only where the host lets the widget write; it
 * returns whether it took the value, and never throws.
 *
 * What the widget hands `setValue` is the widget's: it is read into the SDK's
 * own plain copy (see widget-input.ts), of the same kind as the value it
 * replaces and within the server's bounds, and only that copy reaches the
 * host, which draws it, and the request body. The server checks it again
 * against the manifest's declaration.
 */
export function useWidgetState(
    key: unknown,
): readonly [unknown, (update: unknown) => boolean] {
    const { state } = useWidgetSdk();
    const frame = useWidgetFrame();
    const declared = typeof key === 'string' && hasOwn(state.values, key);
    const value = declared ? state.values[key as string] : undefined;
    const setValue = useMemo(
        () =>
            freeze((update: unknown): boolean =>
                writeWidgetState(state, frame, key, update),
            ),
        [state, frame, key],
    );

    return [value, setValue];
}

/**
 * Writes only inside a gesture of the widget's own frame: a user action on
 * another widget lends it nothing (see gesture.ts).
 */
function writeWidgetState(
    state: WidgetStateHost,
    frame: WidgetFrameToken | null,
    key: unknown,
    update: unknown,
): boolean {
    if (typeof key !== 'string' || !hasOwn(state.values, key)) {
        console.warn(
            typeof key === 'string'
                ? `useWidgetState('${key}'): the manifest declares no state key with that name; nothing was saved.`
                : 'useWidgetState() takes the name of a state key the manifest declares; nothing was saved.',
        );

        return false;
    }

    if (currentWidgetGesture(frame) === null) {
        console.warn(
            'useWidgetState() only saves inside a user action on the widget (an onClick, or the callback of an SDK control such as Input onCommit); nothing was saved.',
        );

        return false;
    }

    if (state.write === undefined) {
        console.warn(
            'useWidgetState() saves nothing here: the state is only read while the dashboard is being edited, in a preview and on the demo account.',
        );

        return false;
    }

    try {
        return state.write(key, (previous) => nextValue(key, update, previous));
    } catch {
        // The widget's error is not passed on: printing it could run its code.
        console.warn(
            `useWidgetState('${key}'): the update threw, so nothing was saved.`,
        );

        return false;
    }
}

/**
 * The new value of `key` as the SDK's frozen plain copy, or undefined when
 * the widget's value is not one the key can hold. A function the widget
 * passed is called with the current value, frozen: data the widget already
 * reads from `value`, never a host object.
 */
function nextValue(
    key: string,
    update: unknown,
    previous: unknown,
): WidgetStateValue | undefined {
    const next =
        typeof update === 'function'
            ? (update as (previous: unknown) => unknown)(deepFreeze(previous))
            : update;
    const copy = readStateValue(next, previous, key);

    if (copy === REFUSED) {
        console.warn(
            `useWidgetState('${key}'): it keeps a ${kindOf(previous)} of strings, finite numbers or booleans (records by keys of 1 to ${MAX_RECORD_KEY_LENGTH} characters), under ${MAX_STATE_BYTES} bytes of JSON; nothing was saved.`,
        );

        return undefined;
    }

    return copy;
}

function kindOf(previous: unknown): string {
    if (isArray(previous)) {
        return 'list';
    }

    return isPlainObject(previous) ? 'record' : `single ${typeof previous}`;
}

/**
 * The widget's value read into a new, frozen host value of the same kind as
 * `previous` (a list stays a list, a record a record, a scalar keeps its
 * type), or REFUSED. It is weighed as the server weighs the state
 * (WidgetStateSchema::bytes): `{"<key>":<value>}` as UTF-8, numbers PHP
 * may write longer counted at their longest, so a value the SDK takes is one
 * the server takes when it is the only key written.
 */
export function readStateValue(
    value: unknown,
    previous: unknown,
    key: string = '',
): WidgetStateValue | typeof REFUSED {
    const copy = isArray(previous)
        ? readList(value, readScalar, MAX_STATE_ITEMS)
        : isPlainObject(previous)
          ? readRecord(value)
          : readSameScalar(value, previous);

    if (copy === null || copy === REFUSED) {
        return REFUSED;
    }

    return stateBytes(key, copy) <= MAX_STATE_BYTES
        ? deepFreeze(copy)
        : REFUSED;
}

/**
 * What `{ [key]: value }` weighs as JSON in UTF-8: JSON.stringify leaves
 * non-ASCII characters and slashes as they are, as the server's encoding
 * does (JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES). A number the
 * server may write longer weighs SERVER_NUMBER_MARGIN more: never less than
 * the server weighs it, so the SDK refuses rather than draw what the server
 * then refuses.
 */
export function stateBytes(key: string, value: WidgetStateValue): number {
    return (
        utf8.encode(`{${stringifyJson(key)}:${stringifyJson(value)}}`).length +
        serverNumberMargin(value)
    );
}

/** The margin of every number in `value` (the SDK's own copy) PHP may write longer. */
function serverNumberMargin(value: WidgetStateValue): number {
    const items: readonly unknown[] = isArray(value)
        ? value
        : typeof value === 'object'
          ? valuesOf(value)
          : [value];
    let margin = 0;

    for (const item of items) {
        if (typeof item === 'number' && writtenLongerByServer(item)) {
            margin += SERVER_NUMBER_MARGIN;
        }
    }

    return margin;
}

function writtenLongerByServer(number: number): boolean {
    const magnitude = absolute(number);

    return (
        magnitude >= PHP_INT_LIMIT ||
        (magnitude > 0 && magnitude < SMALLEST_FIXED)
    );
}

/**
 * Text JSON can carry to the server and back: no lone UTF-16 surrogate,
 * which is no UTF-8 and which the server refuses.
 */
function isWellFormedText(text: string): boolean {
    return !LONE_SURROGATE.test(text);
}

const LONE_SURROGATE =
    /[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/;

const readScalar: Reader<WidgetStateScalar> = (value) => {
    if (typeof value === 'number') {
        // -0 is sent as 0 (JSON.stringify writes it so) and kept as 0: drawn
        // as the server keeps it.
        return isFiniteNumber(value) ? value + 0 : REFUSED;
    }

    if (typeof value === 'string') {
        return isWellFormedText(value) ? value : REFUSED;
    }

    return typeof value === 'boolean' ? value : REFUSED;
};

function readSameScalar(
    value: unknown,
    previous: unknown,
): WidgetStateScalar | typeof REFUSED {
    return typeof value === typeof previous ? readScalar(value) : REFUSED;
}

/**
 * A flat record copied key by key. The keys go in as own data properties,
 * so one named `__proto__` stays a key and never sets a prototype.
 */
function readRecord(
    value: unknown,
): Record<string, WidgetStateScalar> | typeof REFUSED {
    const entries = readEntries(value, MAX_STATE_ITEMS);

    if (entries === null) {
        return REFUSED;
    }

    const copy: Record<string, WidgetStateScalar> = {};

    for (const [key, item] of entries) {
        const scalar = readScalar(item);

        if (
            scalar === REFUSED ||
            key.length < 1 ||
            key.length > MAX_RECORD_KEY_LENGTH ||
            !isWellFormedText(key)
        ) {
            return REFUSED;
        }

        defineProperty(copy, key, {
            value: scalar,
            enumerable: true,
            writable: true,
            configurable: true,
        });
    }

    return copy;
}
