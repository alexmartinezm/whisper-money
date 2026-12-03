import { ownDataValue, REFUSED } from './sdk/widget-input';
import { hasExternalUrl } from './validator/allowlist';
import {
    isChartReservedName,
    ROW_DATA_NAMES,
    ROW_PAINT_NAMES,
} from './validator/chart-attribute-names';

/** How deep a copy goes; anything below is left out. */
export const MAX_CHART_DEPTH = 8;

/** More rows than any chart draws; a longer (or sparse) list is not walked. */
export const MAX_CHART_ITEMS = 50_000;

/** The most keys one row, or an object inside it, may carry. */
const MAX_KEYS = 500;

/**
 * Taken when the module loads, before any widget runs: they belong to frozen
 * constructors (runtime/harden-intrinsics.ts), not to a widget's value.
 */
const { isArray } = Array;
const {
    freeze,
    fromEntries,
    getPrototypeOf,
    hasOwn,
    isFrozen,
    keys: ownKeys,
} = Object;
const { apply } = Reflect;
const OBJECT_PROTOTYPE = Object.prototype;
const timeOfDate: (this: Date) => number = Date.prototype.getTime;

const cache = new WeakMap<object, readonly unknown[]>();

/**
 * Every list and object this module made that holds no date at any depth:
 * frozen, clean, and with nothing left in it that can change, so it may be
 * handed to anyone as it is. A date keeps a time that can change, so a copy
 * that holds one is copied again, with new dates, each time it is handed
 * over.
 */
const inertCopies = new WeakSet<object>();

/** The copy of a frozen value, so the same value keeps the same copy. */
const copyOfFrozen = new WeakMap<object, unknown>();

/**
 * Recharts writes the keys of a data row that name element attributes onto
 * the SVG element it draws, and wires its event names up as handlers. The
 * validator cannot see what a row holds once it has gone through `.map()` or
 * a helper, so the rows a widget hands to a chart are cleaned here, at the
 * boundary, and so is every record a copy holds (sanitizeField):
 *
 * - A field whose name charts keep for themselves (isChartReservedName: an
 *   element attribute, or a name Recharts gives its own entries) reaches the
 *   chart only when it is a paint name whose value follows its grammar
 *   (ROW_PAINT_NAMES), or an everyday data name holding a primitive or a
 *   date (ROW_DATA_NAMES). Every other one is left out: `className`, `id`,
 *   `style`, `href`, `mask`, `width`, `data-*`, `aria-*`, handlers…
 * - Every other field is data, kept as text, numbers, lists and records.
 * - Functions go, and so does text with an external `url()`.
 *
 * The rows are the widget's own values, so nothing here calls a method on
 * them or reads them through a getter (see sdk/widget-input.ts): a list is
 * walked by index over its own data properties, an object by its own data
 * properties, and a date is read with the captured `getTime`. What Recharts
 * gets is a new, frozen copy: it hands rows back to the widget's own
 * `dataKey` and formatter functions, which must not be able to add to them
 * (and get them through cleanCopy, so a date in them is one of their own).
 *
 * Only plain objects, arrays, dates and primitives survive. The result is
 * cached per array, so re-renders with the same data cost nothing.
 */
export function sanitizeChartData(
    data: unknown,
): readonly unknown[] | undefined {
    if (!isArray(data)) {
        return undefined;
    }

    let clean = cache.get(data);

    if (!clean) {
        clean = sanitizeList(data, 0) ?? freeze([]);
        cache.set(data, clean);
    }

    return clean;
}

/**
 * A value as widget code may hold it, and as a chart may take it: a
 * primitive, or a new, deeply frozen copy made of plain objects, lists and
 * dates, read the way sanitizeChartData reads rows. Functions, symbols,
 * elements, class instances (a date aside) and anything past the depth or
 * sizes it walks read as undefined.
 *
 * Whoever gets the answer is its only holder wherever it can change: a
 * date is always a new one. A copy this module made that holds no date is
 * answered as it is, so handing it back costs nothing, and a frozen value
 * that holds none keeps the same copy.
 */
export function cleanCopy(value: unknown): unknown {
    if (
        typeof value !== 'object' ||
        value === null ||
        inertCopies.has(value) ||
        !isFrozen(value)
    ) {
        return sanitizeValue(value, 0);
    }

    if (copyOfFrozen.has(value)) {
        return copyOfFrozen.get(value);
    }

    const copy = sanitizeValue(value, 0);

    if (isInert(copy)) {
        copyOfFrozen.set(value, copy);
    }

    return copy;
}

/** Whether a clean value can be shared: a primitive or an inert copy. */
function isInert(value: unknown): boolean {
    return (
        typeof value !== 'object' || value === null || inertCopies.has(value)
    );
}

function sanitizeValue(value: unknown, depth: number): unknown {
    if (typeof value === 'string') {
        return hasExternalUrl(value) ? undefined : value;
    }

    if (typeof value !== 'object' || value === null) {
        return typeof value === 'function' || typeof value === 'symbol'
            ? undefined
            : value;
    }

    if (inertCopies.has(value)) {
        return value;
    }

    if (depth >= MAX_CHART_DEPTH) {
        return undefined;
    }

    if (isArray(value)) {
        return sanitizeList(value, depth + 1);
    }

    const prototype: unknown = getPrototypeOf(value);

    if (prototype !== OBJECT_PROTOTYPE && prototype !== null) {
        return copyOfDate(value);
    }

    // A React element (or anything shaped like one) is never data.
    return hasOwn(value, '$$typeof')
        ? undefined
        : sanitizeRecord(value, depth + 1);
}

/**
 * A new frozen list of what each element cleans to. A hole or an accessor
 * reads as undefined; a list longer than MAX_CHART_ITEMS is left out whole.
 */
function sanitizeList(
    list: readonly unknown[],
    depth: number,
): readonly unknown[] | undefined {
    const length = ownDataValue(list, 'length');

    if (typeof length !== 'number' || length > MAX_CHART_ITEMS) {
        return undefined;
    }

    const clean: unknown[] = [];
    let inert = true;

    for (let index = 0; index < length; index++) {
        const item = ownDataValue(list, `${index}`);

        clean[index] =
            item === REFUSED ? undefined : sanitizeValue(item, depth);
        inert = inert && isInert(clean[index]);
    }

    return markClean(clean, inert);
}

/**
 * A new frozen object of the own data properties that survive. An accessor
 * is skipped; an object with more than MAX_KEYS keys is left out whole.
 */
function sanitizeRecord(
    record: object,
    depth: number,
): Readonly<Record<string, unknown>> | undefined {
    const keys = ownKeys(record);

    if (keys.length > MAX_KEYS) {
        return undefined;
    }

    const entries: [string, unknown][] = [];
    let inert = true;

    for (let index = 0; index < keys.length; index++) {
        const key = keys[index];
        const item = ownDataValue(record, key);
        const clean =
            item === REFUSED ? undefined : sanitizeField(key, item, depth);

        if (clean !== undefined) {
            entries[entries.length] = [key, clean];
            inert = inert && isInert(clean);
        }
    }

    return markClean(fromEntries(entries) as Record<string, unknown>, inert);
}

/**
 * The field `key` of a record as a chart may get it, or undefined when it is
 * left out. A name charts keep for themselves (isChartReservedName) keeps a
 * paint value of its grammar (ROW_PAINT_NAMES) or, for a data name
 * (ROW_DATA_NAMES), a primitive or a date; any other such name is left out.
 * Every other field is data.
 */
function sanitizeField(key: string, value: unknown, depth: number): unknown {
    if (!isChartReservedName(key)) {
        return sanitizeValue(value, depth);
    }

    if (hasOwn(ROW_PAINT_NAMES, key)) {
        return ROW_PAINT_NAMES[key](value) ? value : undefined;
    }

    return ROW_DATA_NAMES.has(key) && isPrimitiveOrDate(value)
        ? sanitizeValue(value, depth)
        : undefined;
}

/**
 * Whether a value is a primitive, or an object that is neither a list nor a
 * record (sanitizeValue keeps a date of those, and drops the rest).
 */
function isPrimitiveOrDate(value: unknown): boolean {
    if (typeof value !== 'object' || value === null) {
        return true;
    }

    const prototype: unknown = getPrototypeOf(value);

    return (
        !isArray(value) && prototype !== OBJECT_PROTOTYPE && prototype !== null
    );
}

/**
 * A new frozen Date at the same instant when the value really is one,
 * whatever `getTime` the widget may have put on it; any other object goes
 * (a map, a set, a typed array, a boxed primitive, a regular expression…:
 * `getTime` refuses them all).
 */
function copyOfDate(value: object): Date | undefined {
    let time: number;

    try {
        time = apply(timeOfDate, value, []);
    } catch {
        return undefined;
    }

    return markClean(new Date(time), false);
}

function markClean<T extends object>(copy: T, inert: boolean): T {
    freeze(copy);

    if (inert) {
        inertCopies.add(copy);
    }

    return copy;
}
