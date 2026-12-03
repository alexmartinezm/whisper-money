/**
 * The validator already rejects any prop outside an SDK component's closed
 * list, but what reaches it at runtime is still widget code: these read each
 * prop defensively, so a value of the wrong type never reaches the DOM.
 */

/** A class string, or nothing. */
export function classNameOf(value: unknown): string | undefined {
    return typeof value === 'string' ? value : undefined;
}

/** One of the allowed variants, or the first (the default) when it is not. */
export function oneOf<T extends string>(
    value: unknown,
    allowed: readonly [T, ...T[]],
): T {
    return allowed.includes(value as T) ? (value as T) : allowed[0];
}

/** A finite number, or the fallback. */
export function finiteNumber(value: unknown, fallback: number): number {
    return typeof value === 'number' && Number.isFinite(value)
        ? value
        : fallback;
}

/**
 * The longest text an SDK control takes from a widget (a value, a label, a
 * placeholder) or lets the user type in a field. Longer text is refused, not
 * cut: the SDK never calls a method on it.
 */
export const MAX_WIDGET_TEXT_LENGTH = 1000;

/**
 * A string, or a finite number written as one (`value`, `min`…), or nothing:
 * a primitive by `typeof`, never an object whose `toString` would run.
 */
export function textOf(value: unknown): string | undefined {
    if (typeof value === 'string') {
        return value.length <= MAX_WIDGET_TEXT_LENGTH ? value : undefined;
    }

    return typeof value === 'number' && Number.isFinite(value)
        ? String(value)
        : undefined;
}

/** Text a widget shows (a title, an `aria-label`), which only a string can be. */
export function stringOf(value: unknown): string | undefined {
    return typeof value === 'string' && value.length <= MAX_WIDGET_TEXT_LENGTH
        ? value
        : undefined;
}

/** A boolean the widget passed, or nothing (`checked`, `open`). */
export function booleanOf(value: unknown): boolean | undefined {
    return typeof value === 'boolean' ? value : undefined;
}
