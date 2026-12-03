// @vitest-environment node
import { describe, expect, it } from 'vitest';
import { HARDENED_GLOBALS, hardenIntrinsics } from './harden-intrinsics';

describe('hardenIntrinsics', () => {
    hardenIntrinsics();

    it.each(HARDENED_GLOBALS)(
        'freezes %s and the functions it holds',
        (name) => {
            const target = (globalThis as unknown as Record<string, object>)[
                name
            ];

            expect(Object.isFrozen(target)).toBe(true);

            for (const key of Reflect.ownKeys(target)) {
                const value = Object.getOwnPropertyDescriptor(
                    target,
                    key,
                )?.value;

                if (key !== 'prototype' && typeof value === 'function') {
                    expect(Object.isFrozen(value)).toBe(true);
                }
            }
        },
    );

    it('freezes the Intl constructors with their statics', () => {
        expect(Object.isFrozen(Intl.NumberFormat)).toBe(true);
        expect(Object.isFrozen(Intl.NumberFormat.supportedLocalesOf)).toBe(
            true,
        );
        expect(() => {
            (
                Intl.NumberFormat as unknown as Record<string, unknown>
            ).supportedLocalesOf = () => [];
        }).toThrow(TypeError);
    });

    it('stops writes to statics and to the global bindings', () => {
        const global = globalThis as unknown as Record<string, unknown>;

        expect(() => {
            (Array as unknown as Record<string, unknown>).from = () => [];
        }).toThrow(TypeError);
        expect(() => {
            (JSON as unknown as Record<string, unknown>).parse = () => null;
        }).toThrow(TypeError);
        expect(() => {
            (Date as unknown as Record<string, unknown>).now = () => 0;
        }).toThrow(TypeError);
        expect(() => {
            global.Math = {};
        }).toThrow(TypeError);
        expect(() => {
            global.parseInt = () => 0;
        }).toThrow(TypeError);
        expect(Array.from('ab')).toEqual(['a', 'b']);
        expect(new Intl.NumberFormat('en-US').format(1234)).toBe('1,234');
    });

    it('keeps regexes working for host code once RegExp is frozen', () => {
        const pattern = 'b(c)';

        expect(HARDENED_GLOBALS).toContain('RegExp');
        expect(Object.isFrozen(RegExp)).toBe(true);
        expect(/^ab/i.test('ABC')).toBe(true);
        expect(new RegExp(pattern, 'g').test('abcd')).toBe(true);
        expect(RegExp('x').source).toBe('x');
        expect('a-b-c'.replace(/-/g, ' ')).toBe('a b c');
        expect('a1b22'.match(/\d+/g)).toEqual(['1', '22']);
        expect([...'a1b2'.matchAll(/(\d)/g)].map((match) => match[1])).toEqual([
            '1',
            '2',
        ]);
        expect('a1b2c'.split(/\d/)).toEqual(['a', 'b', 'c']);
        expect('x'.replace(/x/, (match) => match.toUpperCase())).toBe('X');

        const sticky = /a/g;

        sticky.lastIndex = 2;
        expect(sticky.lastIndex).toBe(2);
        expect(sticky.exec('aba')?.index).toBe(2);
    });

    it('still updates the legacy RegExp statics where the engine has them', () => {
        const statics = RegExp as unknown as Record<string, unknown>;

        if (!('$1' in RegExp)) {
            return;
        }

        /(b)c/.test('abcd');

        expect(statics.$1).toBe('b');
        expect(statics.lastMatch).toBe('bc');
        expect(statics.leftContext).toBe('a');
        expect(statics.input).toBe('abcd');
    });

    it('refuses new or redefined RegExp statics and keeps its binding', () => {
        const statics = RegExp as unknown as Record<string, unknown>;
        const global = globalThis as unknown as Record<string, unknown>;

        expect(() => {
            statics.escape2 = () => '';
        }).toThrow(TypeError);
        expect(() => {
            Object.defineProperty(RegExp, '$1', { value: 'x' });
        }).toThrow(TypeError);
        expect(() => {
            global.RegExp = function FakeRegExp() {};
        }).toThrow(TypeError);
        expect(global.RegExp).toBe(RegExp);
        expect(Object.isFrozen(RegExp.prototype.exec)).toBe(true);
        expect(() => {
            (RegExp.prototype.exec as unknown as Record<string, unknown>).call =
                () => null;
        }).toThrow(TypeError);

        // A $n static has a setter that ignores the value.
        if ('$1' in RegExp) {
            /(q)/.test('q');

            try {
                statics.$1 = 'widget';
            } catch {
                // Engines without the no-op setter refuse it outright.
            }

            expect(statics.$1).toBe('q');
        }
    });

    function* generator() {
        yield 0;
    }

    it.each([
        ['Object.prototype', {}.hasOwnProperty],
        ['Array.prototype', [].slice],
        ['String.prototype', ''.at],
        ['Number.prototype', (1).toFixed],
        ['Boolean.prototype', true.valueOf],
        ['Date.prototype', new Date().getTime],
        ['Map.prototype', new Map().get],
        ['Set.prototype', new Set().has],
        ['Function.prototype', (() => 1).call],
        ['RegExp.prototype', /a/.test],
        ['Promise.prototype', Promise.resolve().then],
        ['Error.prototype', new Error('x').toString],
        ['the array iterator', [][Symbol.iterator]().next],
        ['the generator prototype', generator().next],
        [
            'Intl.NumberFormat.prototype',
            new Intl.NumberFormat().resolvedOptions,
        ],
        [
            'an accessor of Intl.NumberFormat.prototype',
            Object.getOwnPropertyDescriptor(
                Intl.NumberFormat.prototype,
                'format',
            )?.get,
        ],
    ])('freezes the methods of %s', (_name, method) => {
        expect(Object.isFrozen(method)).toBe(true);
        expect(() => {
            (method as unknown as Record<string, unknown>).call = () => false;
        }).toThrow(TypeError);
        expect(Object.hasOwn(method as object, 'call')).toBe(false);
    });

    it('leaves prototypes alone, so the override mistake never bites the app', () => {
        // Frozen, Object.prototype would make `instance.toString = …` throw in
        // third-party code: only the functions on it are frozen.
        expect(Object.isFrozen(Object.prototype)).toBe(false);
        expect(Object.isExtensible(Object.prototype)).toBe(true);
        expect(Object.isFrozen(Error)).toBe(false);

        for (const prototype of [
            Object.prototype,
            Array.prototype,
            Function.prototype,
            Date.prototype,
            Map.prototype,
            RegExp.prototype,
        ]) {
            expect(Object.isFrozen(prototype)).toBe(false);
        }

        const instance = { toString: () => 'own' };

        expect(String(instance)).toBe('own');
    });

    it('is idempotent', () => {
        expect(() => hardenIntrinsics()).not.toThrow();
    });
});
