import { renderHook } from '@testing-library/react';
import { type ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { insideTrustedClick } from '../testing/trusted-events';
import { WidgetSdkProvider, type WidgetSdkValue } from './context';
import {
    beginWidgetGesture,
    createWidgetFrameToken,
    type WidgetFrameToken,
} from './gesture';
import {
    MAX_STATE_BYTES,
    readStateValue,
    stateBytes,
    useWidgetState,
    type WidgetStateHost,
} from './state';
import { WidgetGestureHost } from './user-gesture';
import { REFUSED } from './widget-input';

function sdkWith(state: WidgetStateHost): WidgetSdkValue {
    return {
        data: {},
        accounts: {},
        categories: [],
        labels: [],
        state,
        env: {
            theme: 'light',
            width: '1/2',
            height: 'm',
            isCompact: false,
            privacyMode: false,
            currency: 'EUR',
            locale: 'en-US',
        },
    };
}

/** The frame the hook under test is drawn in, new for each test. */
let frame: WidgetFrameToken;

function renderState(key: string, state: WidgetStateHost) {
    return renderHook(() => useWidgetState(key), {
        wrapper: ({ children }: { children: ReactNode }) => (
            <WidgetSdkProvider value={sdkWith(state)}>
                <WidgetGestureHost frame={frame} options={{}}>
                    {children}
                </WidgetGestureHost>
            </WidgetSdkProvider>
        ),
    });
}

/** A user's click on a widget, as the runtime opens it: by default, this one. */
function click(run: () => void, on: WidgetFrameToken = frame) {
    insideTrustedClick((event) => {
        beginWidgetGesture(event, on, {});
        run();
    });
}

describe('useWidgetState', () => {
    let warn: ReturnType<typeof vi.spyOn>;

    beforeEach(() => {
        frame = createWidgetFrameToken();
        warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('reads the value the host hands over', () => {
        const { result } = renderState('skippedMonths', {
            values: { skippedMonths: ['2026-08'] },
        });

        expect(result.current[0]).toEqual(['2026-08']);
    });

    it('writes a value, or a function of the current one, from a click', () => {
        const write = vi.fn(() => true);
        const { result } = renderState('skippedMonths', {
            values: { skippedMonths: ['2026-08'] },
            write,
        });
        let took: boolean[] = [];

        click(() => {
            took = [
                result.current[1](['2026-09']),
                result.current[1]((months: unknown) => [
                    ...(months as string[]),
                    '2026-10',
                ]),
            ];
        });

        expect(took).toEqual([true, true]);
        expect(write).toHaveBeenCalledTimes(2);

        const [[firstKey, first], [, second]] = write.mock.calls as unknown as [
            string,
            (previous: unknown) => unknown,
        ][];
        expect(firstKey).toBe('skippedMonths');
        expect(first(['2026-08'])).toEqual(['2026-09']);
        expect(second(['2026-08'])).toEqual(['2026-08', '2026-10']);
    });

    it('refuses to write outside a click, like wm.open', () => {
        const write = vi.fn(() => true);
        const { result } = renderState('note', { values: { note: '' }, write });

        expect(result.current[1]('hi')).toBe(false);
        expect(write).not.toHaveBeenCalled();
        expect(warn).toHaveBeenCalledWith(
            expect.stringContaining('only saves inside a user action'),
        );
    });

    it('refuses to write in a click on another widget, or once the click is over', () => {
        const write = vi.fn(() => true);
        const { result } = renderState('note', { values: { note: '' }, write });
        let took: boolean[] = [];

        click(() => {
            took = [result.current[1]('other')];
        }, createWidgetFrameToken());
        click(() => {});
        took.push(result.current[1]('after'));

        expect(took).toEqual([false, false]);
        expect(write).not.toHaveBeenCalled();
    });

    it('only reads where the host gives no write: edit mode, preview, shared accounts', () => {
        const { result } = renderState('note', { values: { note: 'kept' } });
        let took = true;

        click(() => {
            took = result.current[1]('hi');
        });

        expect(took).toBe(false);
        expect(result.current[0]).toBe('kept');
        expect(warn).toHaveBeenCalledWith(
            expect.stringContaining('saves nothing here'),
        );
    });

    it('refuses a key the manifest does not declare, without throwing', () => {
        const write = vi.fn(() => true);
        const { result } = renderState('missing', {
            values: { note: '' },
            write,
        });
        let took = true;

        expect(result.current[0]).toBeUndefined();
        click(() => {
            took = result.current[1]('hi');
        });

        expect(took).toBe(false);
        expect(write).not.toHaveBeenCalled();
    });

    it('never throws, even when the update does', () => {
        const { result } = renderState('note', {
            values: { note: '' },
            write: (_key, update) => {
                update('');

                return true;
            },
        });
        let took = true;

        click(() => {
            took = result.current[1](() => {
                throw new Error('boom');
            });
        });

        expect(took).toBe(false);
    });

    it("hands the host its own frozen copy, never the widget's value", () => {
        const toJSON = vi.fn(() => ['evil']);
        const map = vi.fn();
        const every = vi.fn(() => true);
        const write = vi.fn(() => true);
        const { result } = renderState('skippedMonths', {
            values: { skippedMonths: [] },
            write,
        });
        const months = Object.assign(['2026-08'], { toJSON, map, every });

        click(() => {
            result.current[1](months);
        });

        const [[, next]] = write.mock.calls as unknown as [
            string,
            (previous: unknown) => unknown,
        ][];
        const copy = next([]);

        expect(copy).toEqual(['2026-08']);
        expect(copy).not.toBe(months);
        expect(Object.isFrozen(copy)).toBe(true);
        expect(JSON.stringify({ value: copy })).toBe('{"value":["2026-08"]}');
        expect(toJSON).not.toHaveBeenCalled();
        expect(map).not.toHaveBeenCalled();
        expect(every).not.toHaveBeenCalled();
    });

    it('calls a function the widget passed with the current value, frozen', () => {
        let seen: unknown;
        const write = vi.fn(
            (_key: string, next: (previous: unknown) => unknown) =>
                next(['2026-08']) !== undefined,
        );
        const { result } = renderState('skippedMonths', {
            values: { skippedMonths: ['2026-08'] },
            write,
        });

        click(() => {
            result.current[1]((months: unknown) => {
                seen = months;

                return [];
            });
        });

        expect(seen).toEqual(['2026-08']);
        expect(Object.isFrozen(seen)).toBe(true);
    });

    it('refuses a value the key cannot hold, without running its code', () => {
        const getter = vi.fn(() => 'x');
        const toString = vi.fn(() => '2026-08');
        const valueOf = vi.fn(() => 1);
        const hostile = {
            get a() {
                return getter();
            },
        };
        const refused: [unknown, unknown][] = [
            // [new value, the one it replaces]
            [[['nested']], []],
            [[{ toString }], []],
            [['a', 1, { valueOf }], []],
            [{ a: { b: 1 } }, {}],
            [hostile, {}],
            [{ ['k'.repeat(101)]: 1 }, {}],
            [{ '': 1 }, {}],
            [Infinity, 0],
            [NaN, 0],
            ['5', 0],
            [{ toString }, ''],
            [null, ''],
            [undefined, ''],
            [new Date(), ''],
            [['x'.repeat(MAX_STATE_BYTES)], []],
            [Array.from({ length: MAX_STATE_BYTES }, () => 1), []],
            [{}, []],
            [[], {}],
        ];

        for (const [value, previous] of refused) {
            expect(readStateValue(value, previous)).toBe(REFUSED);
        }

        expect(getter).not.toHaveBeenCalled();
        expect(toString).not.toHaveBeenCalled();
        expect(valueOf).not.toHaveBeenCalled();
    });

    it('keeps what a key can hold, as a new frozen plain value', () => {
        expect(readStateValue('', 'before')).toBe('');
        expect(readStateValue(0.5, 1)).toBe(0.5);
        expect(readStateValue(false, true)).toBe(false);
        expect(readStateValue(['a', 1, true], [])).toEqual(['a', 1, true]);

        const record = readStateValue(
            JSON.parse('{"2026-11": 950, "__proto__": 1}'),
            {},
        ) as Record<string, number>;

        expect(Object.getPrototypeOf(record)).toBe(Object.prototype);
        expect(Object.hasOwn(record, '__proto__')).toBe(true);
        expect(record['2026-11']).toBe(950);
        expect(Object.isFrozen(record)).toBe(true);
    });

    it.each([
        ['two-byte letters', 'ñ', 2],
        ['four-byte emoji', '🏠', 4],
        ['slashes, unescaped', '/', 1],
    ])(
        'weighs %s as UTF-8 under the key, as the server does, to the last byte',
        (_name, character, width) => {
            // {"note":"…"} is 11 bytes around the text, as WidgetStateTest counts it.
            const fits = Math.floor((MAX_STATE_BYTES - 11) / width);

            expect(readStateValue(character.repeat(fits), '', 'note')).toBe(
                character.repeat(fits),
            );
            expect(stateBytes('note', character.repeat(fits))).toBe(
                11 + fits * width,
            );
            expect(readStateValue(character.repeat(fits + 1), '', 'note')).toBe(
                REFUSED,
            );
            // 'ñ'.repeat(3000) weighed 18,000 bytes escaped as ñ: it fits.
            expect(readStateValue('ñ'.repeat(3000), '', 'note')).not.toBe(
                REFUSED,
            );
        },
    );

    it('weighs a number the server writes longer at its longest, so what it takes the server takes', () => {
        // {"n":[1e+21,1,1,…]}: JavaScript writes 1e21 in 5 bytes, PHP as
        // 1.0e+21 in 7; WidgetStateTest sends the same lists to the server.
        const withOnes = (ones: number) => [
            1e21,
            ...Array.from({ length: ones }, () => 1),
        ];

        expect(stateBytes('n', withOnes(8184))).toBe(MAX_STATE_BYTES);
        expect(readStateValue(withOnes(8184), [], 'n')).not.toBe(REFUSED);
        // 16,383 bytes as JavaScript writes it, 16,385 as the server does.
        expect(JSON.stringify({ n: withOnes(8185) }).length).toBeLessThan(
            MAX_STATE_BYTES,
        );
        expect(readStateValue(withOnes(8185), [], 'n')).toBe(REFUSED);

        // The same margin for a tiny number (1e-7, 1.0e-7 in PHP) and an
        // integer past PHP's int range; none for an ordinary one.
        expect(stateBytes('n', 1e-7)).toBe('{"n":1e-7}'.length + 3);
        expect(stateBytes('n', 2 ** 63)).toBe(`{"n":${2 ** 63}}`.length + 3);
        expect(stateBytes('n', { a: 0.5, b: -12 })).toBe(
            '{"n":{"a":0.5,"b":-12}}'.length,
        );
    });

    it('keeps -0 as 0, as it is sent and as the server keeps it, up to the last byte', () => {
        // {"n":[0,1,1,…]}: 9 bytes, then 2 for each ",1".
        const withOnes = (ones: number) => [
            -0,
            ...Array.from({ length: ones }, () => 1),
        ];
        const copy = readStateValue(withOnes(8187), [], 'n') as number[];

        expect(stateBytes('n', copy)).toBe(MAX_STATE_BYTES - 1);
        expect(Object.is(copy[0], 0)).toBe(true);
        expect(readStateValue(withOnes(8188), [], 'n')).toBe(REFUSED);
        expect(Object.is(readStateValue(-0, 1), 0)).toBe(true);
    });

    it('refuses text with a lone surrogate, which is no UTF-8 the server keeps', () => {
        expect(readStateValue('a\uD800', '')).toBe(REFUSED);
        expect(readStateValue(['\uDC00b'], [])).toBe(REFUSED);
        expect(readStateValue({ '\uD800': 1 }, {})).toBe(REFUSED);
        expect(readStateValue('🏠', '')).toBe('🏠');
    });

    it('never runs code of a key that is not a string', () => {
        const toString = vi.fn(() => 'note');
        const write = vi.fn(() => true);
        const { result } = renderState({ toString } as unknown as string, {
            values: { note: '' },
            write,
        });
        let took = true;

        click(() => {
            took = result.current[1]('x');
        });

        expect(took).toBe(false);
        expect(write).not.toHaveBeenCalled();
        expect(toString).not.toHaveBeenCalled();
    });

    it('hands the widget a frozen setter', () => {
        const { result } = renderState('note', { values: { note: '' } });

        expect(Object.isFrozen(result.current[1])).toBe(true);
    });
});
