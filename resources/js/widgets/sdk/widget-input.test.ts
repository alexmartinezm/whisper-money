import { afterEach, describe, expect, it, vi } from 'vitest';
import { ownDataValue, REFUSED } from './widget-input';

describe('ownDataValue', () => {
    afterEach(() => {
        delete (Object.prototype as Record<string, unknown>).value;
    });

    it('answers an own data property, and refuses an absent or inherited one', () => {
        expect(ownDataValue({ a: 1 }, 'a')).toBe(1);
        expect(ownDataValue({ a: undefined }, 'a')).toBeUndefined();
        expect(ownDataValue({}, 'a')).toBe(REFUSED);
        expect(ownDataValue(Object.create({ a: 1 }), 'a')).toBe(REFUSED);
    });

    it('refuses an accessor without running it, whatever descriptors inherit', () => {
        const getter = vi.fn(() => 1);
        const target = Object.defineProperty({}, 'a', { get: getter });

        Object.defineProperty(Object.prototype, 'value', {
            value: 'inherited',
            configurable: true,
            writable: true,
        });

        expect(ownDataValue(target, 'a')).toBe(REFUSED);
        expect(getter).not.toHaveBeenCalled();
    });
});
