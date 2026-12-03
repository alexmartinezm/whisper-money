/**
 * Reading a value a widget handed the SDK (`wm.open`, `wm.download`, …).
 *
 * A widget may write own properties on its own objects and arrays, and
 * `Array.prototype` / `Object.prototype` are not frozen (only their
 * functions are), so an own `every`, `forEach`, `map`, `toString`,
 * `valueOf`, `toJSON` or `then`, or a getter, shadows the real one. Host code
 * therefore never calls a method on a widget's value, never reads one of its
 * properties through `[[Get]]` (a getter is widget code), and never passes it
 * on: it reads own data properties through the descriptors below, checks each
 * value with `typeof`, and copies what it accepts into a NEW host value. Only
 * the copy goes on to host or library code.
 *
 * The statics are captured at module load: they belong to frozen
 * constructors (runtime/harden-intrinsics.ts), not to the widget's value.
 */
const isArray = Array.isArray;
const describeOwn = Object.getOwnPropertyDescriptor;
const hasOwn = Object.hasOwn;
const ownKeys = Object.keys;
const prototypeOf = Object.getPrototypeOf;
const OBJECT_PROTOTYPE = Object.prototype;

/** The most items any list a widget hands the SDK may hold. */
export const MAX_WIDGET_LIST_ITEMS = 100;

/** What a reader answers for a value it does not accept. */
export const REFUSED: unique symbol = Symbol('refused');

/** Reads one value, answering the host's own copy of it, or REFUSED. */
export type Reader<T> = (value: unknown) => T | typeof REFUSED;

/**
 * An own data property's value, or REFUSED when there is none: absent,
 * inherited, or an accessor (whose getter would be widget code).
 */
export function ownDataValue(
    target: object,
    key: string,
): unknown | typeof REFUSED {
    const descriptor = describeOwn(target, key);

    // `in` would also find a `value` the descriptor inherits.
    return descriptor !== undefined && hasOwn(descriptor, 'value')
        ? descriptor.value
        : REFUSED;
}

/** An object literal (or a null-prototype object): no array, no class instance. */
export function isPlainObject(
    value: unknown,
): value is Record<string, unknown> {
    if (typeof value !== 'object' || value === null || isArray(value)) {
        return false;
    }

    const prototype = prototypeOf(value);

    return prototype === OBJECT_PROTOTYPE || prototype === null;
}

/**
 * A primitive as text; '' for null, undefined, a symbol, an object or a
 * function. `String()` on an object would call the widget's own `toString`.
 */
export function primitiveText(value: unknown): string {
    if (typeof value === 'string') {
        return value;
    }

    return typeof value === 'number' ||
        typeof value === 'boolean' ||
        typeof value === 'bigint'
        ? `${value}`
        : '';
}

/**
 * A primitive as the number `Number()` reads from it; NaN for a symbol, an
 * object or a function. `Number()` on an object would call the widget's own
 * `valueOf`.
 */
export function primitiveNumber(value: unknown): number {
    return value === null ||
        (typeof value !== 'object' &&
            typeof value !== 'function' &&
            typeof value !== 'symbol')
        ? Number(value)
        : NaN;
}

/**
 * A widget's array as a new host array of what `readItem` makes of each
 * element, or null: not an array, more than `maxItems` elements, a hole, an
 * accessor, or an element `readItem` refuses. `length` is read once, from the
 * array's own data property, so a subclass cannot lie about it.
 */
export function readList<T>(
    value: unknown,
    readItem: Reader<T>,
    maxItems: number = MAX_WIDGET_LIST_ITEMS,
): T[] | null {
    if (!isArray(value)) {
        return null;
    }

    const length = ownDataValue(value, 'length');

    if (typeof length !== 'number' || length > maxItems) {
        return null;
    }

    const copy: T[] = [];

    for (let index = 0; index < length; index++) {
        const item = ownDataValue(value, String(index));
        const read = item === REFUSED ? REFUSED : readItem(item);

        if (read === REFUSED) {
            return null;
        }

        copy[index] = read;
    }

    return copy;
}

/**
 * A widget's plain object as a new host list of its own `[key, value]`
 * pairs, or null: not a plain object, more than `maxKeys` keys, or an
 * accessor among them. The values are still the widget's: each one is read
 * again by whoever takes it.
 */
export function readEntries(
    value: unknown,
    maxKeys: number = MAX_WIDGET_LIST_ITEMS,
): [string, unknown][] | null {
    if (!isPlainObject(value)) {
        return null;
    }

    const keys = ownKeys(value);

    if (keys.length > maxKeys) {
        return null;
    }

    const entries: [string, unknown][] = [];

    for (let index = 0; index < keys.length; index++) {
        const key = keys[index];
        const item = ownDataValue(value, key);

        if (item === REFUSED) {
            return null;
        }

        entries[index] = [key, item];
    }

    return entries;
}
