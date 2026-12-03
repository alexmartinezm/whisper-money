import { createElement } from 'react';
import { describe, expect, it, vi } from 'vitest';
import { cleanCopy, sanitizeChartData } from './sanitize-chart-data';

const leak = (): void => {};

describe('sanitizeChartData', () => {
    it('answers nothing for a value that is no array', () => {
        expect(sanitizeChartData(undefined)).toBeUndefined();
        expect(sanitizeChartData({ length: 1, 0: { a: 1 } })).toBeUndefined();
        expect(sanitizeChartData('rows')).toBeUndefined();
    });

    it('keeps plain rows, nested lists and dates, as copies', () => {
        const when = new Date('2026-10-11T00:00:00Z');
        const rows = [{ name: 'a', total: 1, parts: [1, 2], when, none: null }];
        const clean = sanitizeChartData(rows);

        expect(clean).toEqual([
            { name: 'a', total: 1, parts: [1, 2], when, none: null },
        ]);
        expect(clean).not.toBe(rows);
        expect(clean![0]).not.toBe(rows[0]);
        expect((clean![0] as { when: Date }).when).not.toBe(when);
    });

    it('drops handlers, functions, loading attributes and external urls', () => {
        const clean = sanitizeChartData([
            {
                total: 1,
                onClick: leak,
                onMouseEnter: 'x',
                formatter: leak,
                style: { filter: 'none' },
                href: 'https://evil.test/',
                ref: {},
                children: 'x',
                dangerouslySetInnerHTML: { __html: 'x' },
                fill: 'url(https://evil.test/x.svg#a)',
                stroke: 'url(#grad)',
                nested: { onClick: leak, mask: 'url(//evil.test/m)', ok: 1 },
            },
        ]);

        expect(clean).toEqual([
            { total: 1, stroke: 'url(#grad)', nested: { ok: 1 } },
        ]);
    });

    it('drops class instances and anything past the depth it walks', () => {
        class Row {
            total = 1;
        }

        let deep: unknown = { leaf: 1 };

        for (let level = 0; level < 10; level++) {
            deep = { deep };
        }

        expect(sanitizeChartData([new Row(), new Map(), { a: 1 }])).toEqual([
            undefined,
            undefined,
            { a: 1 },
        ]);
        expect(JSON.stringify(sanitizeChartData([deep]))).not.toContain('leaf');
    });

    it('never calls a method the widget put on its list', () => {
        const raw = [{ total: 1, onMouseEnter: leak }];
        const rows = [{ total: 1 }] as unknown as unknown[] &
            Record<string, unknown>;
        const called = vi.fn(() => raw);

        for (const name of [
            'map',
            'forEach',
            'filter',
            'flatMap',
            'every',
            'some',
            'reduce',
            'slice',
            'concat',
            'entries',
            'values',
            'keys',
            'toJSON',
            'toString',
            'valueOf',
        ]) {
            rows[name] = called;
        }

        rows[Symbol.iterator as unknown as string] = called;

        const nested = [1, 2] as unknown as Record<string, unknown>;

        nested.map = called;

        expect(sanitizeChartData([rows[0], { nested }])).toEqual([
            { total: 1 },
            { nested: [1, 2] },
        ]);
        expect(sanitizeChartData(rows)).toEqual([{ total: 1 }]);
        expect(called).not.toHaveBeenCalled();
    });

    it('never runs a getter, on a row or on the list', () => {
        const getter = vi.fn(() => leak);
        const row = Object.defineProperty({ total: 1 }, 'label', {
            get: getter,
            enumerable: true,
        });
        const rows: unknown[] = [row, { total: 2 }];

        Object.defineProperty(rows, 1, { get: getter, enumerable: true });

        expect(sanitizeChartData(rows)).toEqual([{ total: 1 }, undefined]);
        expect(getter).not.toHaveBeenCalled();
    });

    it('reads a date with the real getTime, whatever the widget put on it', () => {
        const when = new Date('2026-10-11T00:00:00Z');
        const called = vi.fn(() => ({ valueOf: leak }));

        Object.assign(when, {
            getTime: called,
            valueOf: called,
            toString: called,
            toJSON: called,
        });

        const fake = Object.create(Date.prototype) as Date;
        const clean = sanitizeChartData([{ when, fake }]) as [
            { when: Date; fake?: unknown },
        ];

        expect(Object.getPrototypeOf(clean[0].when)).toBe(Date.prototype);
        expect(Object.keys(clean[0].when)).toEqual([]);
        expect(Date.prototype.getTime.call(clean[0].when)).toBe(
            Date.UTC(2026, 9, 11),
        );
        expect(clean[0]).not.toHaveProperty('fake');
        expect(called).not.toHaveBeenCalled();
    });

    it('answers frozen rows, so a dataKey function cannot add a handler', () => {
        const clean = sanitizeChartData([
            { total: 1, parts: [{ value: 1 }] },
        ]) as [{ total: number; parts: [{ value: number }] }];

        expect(Object.isFrozen(clean)).toBe(true);
        expect(Object.isFrozen(clean[0])).toBe(true);
        expect(Object.isFrozen(clean[0].parts)).toBe(true);
        expect(Object.isFrozen(clean[0].parts[0])).toBe(true);
        expect(() => {
            (clean[0] as Record<string, unknown>).onMouseEnter = leak;
        }).toThrow(TypeError);
    });

    it('does not walk a sparse list or a row with too many keys', () => {
        const sparse: unknown[] = [];

        sparse.length = 4_000_000_000;

        const wide = Object.fromEntries(
            Array.from({ length: 501 }, (_, index) => [`k${index}`, index]),
        );

        expect(sanitizeChartData(sparse)).toEqual([]);
        expect(sanitizeChartData([wide, { sparse }, [undefined, 1]])).toEqual([
            undefined,
            {},
            [undefined, 1],
        ]);
    });

    it('keeps an own __proto__ key as data, not as the prototype', () => {
        const row = JSON.parse('{"__proto__": {"onClick": 1, "a": 1}}');
        const clean = sanitizeChartData([row]) as [Record<string, unknown>];

        expect(Object.getPrototypeOf(clean[0])).toBe(Object.prototype);
        expect(Object.hasOwn(clean[0], '__proto__')).toBe(true);
        expect(clean[0].onClick).toBeUndefined();
    });

    it('answers the same copy for the same list', () => {
        const rows = [{ total: 1 }];

        expect(sanitizeChartData(rows)).toBe(sanitizeChartData(rows));
    });

    it('keeps only data: no element, symbol or element-shaped object', () => {
        const element = createElement('b');
        const shaped = { $$typeof: Symbol.for('react.transitional.element') };

        expect(
            sanitizeChartData([
                { element, shaped, mark: Symbol('x'), list: [element] },
            ]),
        ).toEqual([{ list: [undefined] }]);
    });

    it('keeps a field named like an element attribute only as paint or plain data, at every depth', () => {
        const when = new Date(5);
        const fields = {
            className: 'a',
            id: 1,
            mask: 'image-set("https://evil.test/a.png" 1x)',
            cursor: 'image-set("https://evil.test/b.png" 1x), auto',
            filter: 'none',
            width: 10,
            tabIndex: 0,
            role: 'img',
            'data-x': 'a',
            'aria-label': 'a',
            fill: 'image-set("https://evil.test/c.png" 1x)',
            stroke: 'RGB(0, 0, 0)',
            strokeWidth: '2em',
            strokeDasharray: 'url(#a)',
            opacity: true,
            name: 'Casa',
            x: [1],
            y: { a: 1 },
            from: when,
            key: 'k',
            total: { width: 1, id: 2, v: 3 },
        };
        const clean = sanitizeChartData([fields]) as [Record<string, unknown>];

        expect(clean).toEqual([
            { name: 'Casa', from: when, key: 'k', total: { v: 3 } },
        ]);
        expect(cleanCopy({ nested: [fields] })).toEqual({ nested: clean });
    });

    it('keeps text with a backslash and a parenthesis, as data and as a name', () => {
        const row = { name: 'C:\\docs (1)', label: 'Total \\ (EUR)', v: 1 };

        expect(sanitizeChartData([row])).toEqual([row]);
        expect(cleanCopy(row)).toEqual(row);
    });

    it('freezes the dates it copies', () => {
        const [row] = sanitizeChartData([{ when: new Date(0) }]) as [
            { when: Date },
        ];

        expect(Object.isFrozen(row.when)).toBe(true);
    });
});

describe('cleanCopy', () => {
    it('answers a primitive as it is and drops a function or a symbol', () => {
        expect(cleanCopy(1)).toBe(1);
        expect(cleanCopy('a')).toBe('a');
        expect(cleanCopy(null)).toBeNull();
        expect(cleanCopy(leak)).toBeUndefined();
        expect(cleanCopy(Symbol('x'))).toBeUndefined();
        expect(cleanCopy('url(https://evil.test/x)')).toBeUndefined();
    });

    it('answers a copy of its own as it is', () => {
        const copy = cleanCopy({ a: [1] }) as { a: number[] };
        const [row] = sanitizeChartData([{ total: 1 }])!;

        expect(cleanCopy(copy)).toBe(copy);
        expect(cleanCopy(copy.a)).toBe(copy.a);
        expect(cleanCopy(row)).toBe(row);
        expect(cleanCopy({ row }) as { row: unknown }).toEqual({ row });
        expect((cleanCopy({ row }) as { row: unknown }).row).toBe(row);
    });

    it('keeps the same copy for the same frozen value, and copies a value that may change', () => {
        const frozen = Object.freeze({ a: 1 });
        const open = { a: 1 };

        expect(cleanCopy(frozen)).toBe(cleanCopy(frozen));
        expect(cleanCopy(open)).not.toBe(cleanCopy(open));
        expect(Object.isFrozen(cleanCopy(open))).toBe(true);
    });

    it('answers a new date at the same instant, every time', () => {
        const [row] = sanitizeChartData([{ when: new Date(5) }]) as [
            { when: Date },
        ];
        const copies = [
            cleanCopy(row.when),
            cleanCopy(row.when),
            cleanCopy(Object.freeze(new Date(5))),
        ] as Date[];

        for (const copy of copies) {
            expect(copy).toBeInstanceOf(Date);
            expect(copy.getTime()).toBe(5);
            expect(copy).not.toBe(row.when);
        }

        expect(copies[0]).not.toBe(copies[1]);
    });

    it('copies a copy that holds a date again, with dates of its own, and shares only what holds none', () => {
        const [row] = sanitizeChartData([
            {
                name: 'a',
                when: new Date(5),
                plain: { v: [1] },
                deep: [{ at: new Date(6) }],
            },
        ]) as [
            {
                when: Date;
                plain: object;
                deep: [{ at: Date }];
            },
        ];
        const copy = cleanCopy(row) as typeof row;
        const again = cleanCopy({ row }) as { row: typeof row };

        expect(copy).toEqual(row);
        expect(copy).not.toBe(row);
        expect(Object.isFrozen(copy)).toBe(true);
        expect(copy.when).not.toBe(row.when);
        expect(copy.deep[0].at).not.toBe(row.deep[0].at);
        expect(copy.deep[0].at.getTime()).toBe(6);
        expect(copy.plain).toBe(row.plain);
        expect(again.row.when).not.toBe(row.when);
        expect(again.row.when).not.toBe(copy.when);
    });

    it('keeps the copy of a frozen value only when it holds no date', () => {
        const frozen = Object.freeze({ when: new Date(5) });
        const first = cleanCopy(frozen) as { when: Date };
        const second = cleanCopy(frozen) as { when: Date };

        expect(first).not.toBe(second);
        expect(first.when).not.toBe(second.when);
        expect(first.when).not.toBe(frozen.when);
        expect(second.when.getTime()).toBe(5);
    });

    it('drops every object with state of its own but a date', () => {
        const kinds = [
            new Map([[1, 1]]),
            new Set([1]),
            new WeakMap(),
            new WeakSet(),
            new Uint8Array([1]),
            new ArrayBuffer(1),
            new DataView(new ArrayBuffer(1)),
            Object(1),
            Object('a'),
            Object(true),
            Object(1n),
            Object(Symbol('s')),
            /a/g,
            Promise.resolve(1),
            new Error('e'),
        ];

        for (const kind of kinds) {
            expect(cleanCopy(kind)).toBeUndefined();

            // A typed array with elements cannot be frozen.
            if (!(kind instanceof Uint8Array)) {
                expect(cleanCopy(Object.freeze(kind))).toBeUndefined();
            }
        }

        expect(sanitizeChartData([{ kinds }])).toEqual([
            { kinds: kinds.map(() => undefined) },
        ]);
    });
});
