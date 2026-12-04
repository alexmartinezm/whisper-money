import { isGetForbiddenKey } from '../validator/sdk-spec';
import { ownDataValue, REFUSED } from './widget-input';

/**
 * `obj[key]` for a key computed at runtime, the only way a widget may read
 * one: the validator rejects `x[key]`. It reads own properties only, so no key
 * reaches a prototype (`constructor`, `__proto__`, `toString`), and it refuses
 * the forbidden names (and React's `__react…` keys) outright, even as own
 * properties of a data row. An own getter reads as `undefined` too: only a
 * stored value is answered.
 * An element answers nothing either: it is used, never inspected.
 * Anything it will not read comes back `undefined`, never an error, so a
 * widget that probes a missing field keeps rendering.
 */
export function get(object: unknown, key: unknown): unknown {
    if (typeof object !== 'object' || object === null) {
        return undefined;
    }

    if (typeof key !== 'string' && typeof key !== 'number') {
        return undefined;
    }

    if (ownDataValue(object, '$$typeof') !== REFUSED) {
        return undefined;
    }

    const name = String(key);

    if (isGetForbiddenKey(name)) {
        return undefined;
    }

    const value = ownDataValue(object, name);

    return value === REFUSED ? undefined : value;
}
