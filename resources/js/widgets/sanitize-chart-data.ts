import { ownDataValue, REFUSED } from './sdk/widget-input';
import { hasExternalUrl } from './validator/allowlist';

/** Row keys Recharts would spread onto SVG elements that do more than paint. */
const DROPPED_KEYS: ReadonlySet<string> = new Set([
    'style',
    'href',
    'xlinkHref',
    'ref',
    'children',
    'dangerouslySetInnerHTML',
]);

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

/** Every list, object and date this module made: frozen, and clean. */
const cleanCopies = new WeakSet<object>();

/** The copy of a frozen value, so the same value keeps the same copy. */
const copyOfFrozen = new WeakMap<object, unknown>();

/**
 * Recharts spreads every key of a data row onto the SVG element it draws and
 * wires `on*` keys up as event handlers. The validator cannot see what a row
 * holds once it has gone through `.map()` or a helper, so the rows a widget
 * hands to a chart are cleaned here, at the boundary: functions and `on*`
 * keys go (a handler would receive the event, and `event.view` is `window`),
 * as do attributes that load or run things and any string with an external
 * `url()` (`filter`, `mask`, `clipPath`, `fill`…).
 *
 * The rows are the widget's own values, so nothing here calls a method on
 * them or reads them through a getter (see sdk/widget-input.ts): a list is
 * walked by index over its own data properties, an object by its own data
 * properties, and a date is read with the captured `getTime`. What Recharts
 * gets is a new, frozen copy: it hands rows back to the widget's own
 * `dataKey` and formatter functions, which must not be able to add to them.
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
 * elements, class instances and anything past the depth or sizes it walks
 * read as undefined. A copy this module made is answered as it is, so
 * handing it back costs nothing; a frozen value keeps the same copy.
 */
export function cleanCopy(value: unknown): unknown {
    if (typeof value !== 'object' || value === null || cleanCopies.has(value)) {
        return sanitizeValue(value, 0);
    }

    if (!isFrozen(value)) {
        return sanitizeValue(value, 0);
    }

    if (!copyOfFrozen.has(value)) {
        copyOfFrozen.set(value, sanitizeValue(value, 0));
    }

    return copyOfFrozen.get(value);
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

    if (cleanCopies.has(value)) {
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

    for (let index = 0; index < length; index++) {
        const item = ownDataValue(list, `${index}`);

        clean[index] =
            item === REFUSED ? undefined : sanitizeValue(item, depth);
    }

    return markClean(clean);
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

    for (let index = 0; index < keys.length; index++) {
        const key = keys[index];

        if (/^on[A-Z]/.test(key) || DROPPED_KEYS.has(key)) {
            continue;
        }

        const item = ownDataValue(record, key);
        const clean = item === REFUSED ? undefined : sanitizeValue(item, depth);

        if (clean !== undefined) {
            entries[entries.length] = [key, clean];
        }
    }

    return markClean(fromEntries(entries) as Record<string, unknown>);
}

/**
 * A new frozen Date at the same instant when the value really is one,
 * whatever `getTime` the widget may have put on it; any other object goes.
 */
function copyOfDate(value: object): Date | undefined {
    let time: number;

    try {
        time = apply(timeOfDate, value, []);
    } catch {
        return undefined;
    }

    return markClean(new Date(time));
}

function markClean<T extends object>(copy: T): T {
    freeze(copy);
    cleanCopies.add(copy);

    return copy;
}
