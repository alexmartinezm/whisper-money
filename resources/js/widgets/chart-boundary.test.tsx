import { render } from '@testing-library/react';
import {
    type ComponentType,
    createElement,
    Fragment,
    type ReactElement,
} from 'react';
import { jsx } from 'react/jsx-runtime';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import {
    CHART_PROP_KINDS,
    CHILDREN_TREATMENTS,
    createChartBoundary,
    FUNCTION_TREATMENTS,
    isChartBoundary,
    wrapWidgetFunction,
} from './chart-boundary';
import { sanitizeChartData } from './sanitize-chart-data';
import { RECHARTS_COMPONENTS } from './validator/component-props';
import { createWidgetModuleRegistry } from './widget-module-registry';

type Props = Record<string, unknown>;

/** What each stand-in Recharts component was drawn with, by name. */
let drawn: Map<string, Props>;

/** Stand-ins for Recharts: each records the props it gets. */
const standIns: Record<string, ComponentType<Props>> = Object.fromEntries(
    Object.keys(RECHARTS_COMPONENTS).map((name) => {
        const StandIn = (props: Props) => {
            drawn.set(name, props);

            return null;
        };

        StandIn.displayName = name;

        return [name, StandIn];
    }),
);

const boundary = createChartBoundary(standIns);

beforeEach(() => {
    drawn = new Map();
});

/**
 * The props Recharts' `name` gets when a widget draws it with `props`. Made
 * with `jsx()`, as compiled widgets do: React keeps the props object as it
 * is, getters included.
 */
function propsReaching(name: string, props: Props): Props {
    render(jsx(boundary[name], props));

    return drawn.get(name)!;
}

function leak(): void {}

describe('the registry', () => {
    it('hands out every Recharts component behind its boundary, and nothing else', async () => {
        const recharts = await import('recharts');
        const registry = await createWidgetModuleRegistry({});
        const handedOut = registry.recharts;

        expect(Object.keys(handedOut).sort()).toEqual(
            Object.keys(RECHARTS_COMPONENTS).sort(),
        );

        for (const name of Object.keys(RECHARTS_COMPONENTS)) {
            expect(isChartBoundary(handedOut[name]), name).toBe(true);
            expect(handedOut[name], name).not.toBe(
                (recharts as Record<string, unknown>)[name],
            );
        }
    });

    it('declares how every prop that takes a function or a key is treated', () => {
        for (const [component, props] of Object.entries(RECHARTS_COMPONENTS)) {
            for (const [prop, kind] of Object.entries(props)) {
                const treatment = FUNCTION_TREATMENTS[component]?.[prop];

                expect(CHART_PROP_KINDS.has(kind), `${component}.${prop}`).toBe(
                    true,
                );

                if (kind === 'dataKey') {
                    expect(treatment, `${component}.${prop}`).toBe('key');
                } else if (kind === 'formatter') {
                    expect(treatment, `${component}.${prop}`).toBeDefined();
                    expect(treatment, `${component}.${prop}`).not.toBe('key');
                } else {
                    expect(treatment, `${component}.${prop}`).toBeUndefined();
                }
            }
        }

        for (const [component, props] of Object.entries(FUNCTION_TREATMENTS)) {
            for (const prop of Object.keys(props)) {
                expect(
                    RECHARTS_COMPONENTS[component]?.[prop],
                    `${component}.${prop}`,
                ).toMatch(/^(dataKey|formatter)$/);
            }
        }

        for (const component of Object.keys(CHILDREN_TREATMENTS)) {
            expect(Object.hasOwn(RECHARTS_COMPONENTS, component)).toBe(true);
        }
    });

    it('refuses a Recharts module that lacks a component', () => {
        const withoutBar = Object.fromEntries(
            Object.entries(standIns).filter(([name]) => name !== 'Bar'),
        );

        expect(() => createChartBoundary(withoutBar)).toThrow('Bar');
    });
});

describe('listed props', () => {
    it('passes Recharts only the props its list holds', () => {
        const props = propsReaching('Bar', {
            dataKey: 'v',
            fill: 'red',
            onClick: leak,
            onMouseEnter: leak,
            shape: leak,
            label: 'x',
            activeBar: leak,
            content: leak,
            ref: leak,
            dangerouslySetInnerHTML: { __html: 'x' },
        });

        expect(props).toEqual({ dataKey: 'v', fill: 'red' });
    });

    it('reads each prop as an own data property, never through a getter', () => {
        const getter = vi.fn(() => 'v');
        const props = Object.defineProperty({ fill: 'red' }, 'dataKey', {
            get: getter,
            enumerable: true,
        });

        expect(propsReaching('Bar', props)).toEqual({ fill: 'red' });
        expect(getter).not.toHaveBeenCalled();
    });

    it.each([
        ['total', 'total'],
        ['target', 'target'],
        ['Gasto total', 'Gasto total'],
        [0, 0],
        [2.5, 2.5],
        ['a.b', undefined],
        ['rows[0]', undefined],
        ['a]', undefined],
        ['', undefined],
        ['constructor', undefined],
        ['toString', undefined],
        ['__proto__', undefined],
        ['hasOwnProperty', undefined],
        ['view', undefined],
        ['__reactFiber$x', undefined],
        [Number.NaN, undefined],
        [Number.POSITIVE_INFINITY, undefined],
        [{ key: 'total' }, undefined],
        [['total'], undefined],
        [true, undefined],
    ])('a chart key is a plain name or a number: %s', (key, expected) => {
        expect(propsReaching('Line', { dataKey: key }).dataKey).toBe(expected);
        expect(propsReaching('Pie', { nameKey: key }).nameKey).toBe(expected);
        expect(propsReaching('XAxis', { dataKey: key }).dataKey).toBe(expected);
    });

    it.each([
        ['a', 'a'],
        [1, 1],
        ['constructor', undefined],
        ['a.b', undefined],
        [{}, undefined],
    ])('a chart id is a plain name or a number: %s', (id, expected) => {
        const props = propsReaching('Bar', {
            stackId: id,
            xAxisId: id,
            yAxisId: id,
        });

        expect([props.stackId, props.xAxisId, props.yAxisId]).toEqual([
            expected,
            expected,
            expected,
        ]);
    });

    it('takes a real boolean, text, a class name and a color that loads nothing', () => {
        expect(
            propsReaching('Line', {
                dot: 'true',
                activeDot: false,
                stroke: 'url(https://evil.test/x)',
                fill: 'url(#grad)',
            }),
        ).toEqual({ activeDot: false, fill: 'url(#grad)' });
        expect(
            propsReaching('ReferenceLine', {
                label: { toString: leak },
                stroke: 3,
            }),
        ).toEqual({ stroke: 3 });
        expect(propsReaching('ReferenceLine', { label: 'Meta' })).toEqual({
            label: 'Meta',
        });
        expect(
            propsReaching('CartesianGrid', { className: { toString: leak } }),
        ).toEqual({});
        expect(propsReaching('Bar', { fill: { toString: leak } })).toEqual({});
    });

    it.each([
        ['Bar', 'fill'],
        ['Line', 'stroke'],
        ['Pie', 'stroke'],
        ['CartesianGrid', 'stroke'],
        ['ReferenceLine', 'stroke'],
    ])(
        'takes for %s %s only a color a paint takes, or a number',
        (name, prop) => {
            const refused = [
                'image-set("https://evil.test/a.png" 1x)',
                'u\\72l(https://evil.test/a.svg#m)',
                'RGB(0, 0, 0)',
                'var(--x, src("https://evil.test/a.svg#m"))',
            ];

            for (const color of refused) {
                expect(propsReaching(name, { [prop]: color })).toEqual({});
            }

            for (const color of [
                'var(--color-chart-1)',
                '#fff',
                'url(#g)',
                7,
            ]) {
                expect(propsReaching(name, { [prop]: color })).toEqual({
                    [prop]: color,
                });
            }

            expect(
                propsReaching('XAxis', {
                    tick: { fill: refused[0], fontSize: 'C:\\docs (1)' },
                }).tick,
            ).toEqual({ fontSize: 'C:\\docs (1)' });
        },
    );

    it('copies a style with only its listed keys and values that load nothing', () => {
        const style = propsReaching('Tooltip', {
            contentStyle: {
                borderRadius: 8,
                color: 'var(--x)',
                backgroundImage: 'url(https://evil.test/x)',
                boxShadow: 'url(https://evil.test/x)',
                margin: { toString: leak },
                position: 'fixed',
            },
        }).contentStyle;

        expect(style).toEqual({ borderRadius: 8, color: 'var(--x)' });
        expect(Object.isFrozen(style)).toBe(true);

        const getter = vi.fn(() => 1);

        expect(
            propsReaching('Legend', {
                wrapperStyle: Object.defineProperty({}, 'opacity', {
                    get: getter,
                    enumerable: true,
                }),
            }),
        ).toEqual({});
        expect(getter).not.toHaveBeenCalled();
    });

    it('takes a tick as a boolean or an object of its listed keys', () => {
        expect(propsReaching('XAxis', { tick: false }).tick).toBe(false);
        expect(
            propsReaching('XAxis', {
                tick: {
                    fontSize: 12,
                    fill: 'url(https://evil.test/x)',
                    onClick: leak,
                    angle: leak,
                },
            }).tick,
        ).toEqual({ fontSize: 12 });
        expect(propsReaching('XAxis', { tick: leak })).toEqual({});
    });

    it('copies a value with no function, element or getter at any depth', () => {
        const getter = vi.fn(() => leak);
        const domain = Object.assign([0, leak, 'auto', { a: leak, b: 1 }], {
            map: leak,
        });
        const padding = Object.defineProperty(
            { left: 4, nested: [[leak]] },
            'right',
            { get: getter, enumerable: true },
        );
        const props = propsReaching('XAxis', {
            domain,
            padding,
            scale: leak,
            interval: createElement('div'),
        });

        expect(props).toEqual({
            domain: [0, undefined, 'auto', { b: 1 }],
            padding: { left: 4, nested: [[undefined]] },
        });
        expect(Object.isFrozen(props.domain)).toBe(true);
        expect(Object.hasOwn(props.domain as object, 'map')).toBe(false);
        expect(getter).not.toHaveBeenCalled();
    });

    it.each([
        ['BarChart', 'stackOffset'],
        ['BarChart', 'layout'],
        ['Line', 'type'],
        ['Area', 'baseValue'],
        ['Bar', 'legendType'],
        ['Bar', 'name'],
        ['XAxis', 'scale'],
        ['XAxis', 'type'],
        ['XAxis', 'orientation'],
        ['XAxis', 'interval'],
        ['XAxis', 'padding'],
        ['Legend', 'align'],
        ['Legend', 'verticalAlign'],
        ['Legend', 'iconType'],
        ['Tooltip', 'trigger'],
        ['ReferenceLine', 'ifOverflow'],
    ])(
        'a text value of <%s> %s is not a name every object has',
        (name, prop) => {
            for (const text of [
                'constructor',
                'toString',
                'valueOf',
                'hasOwnProperty',
                'isPrototypeOf',
                '__proto__',
                '__defineGetter__',
            ]) {
                expect(propsReaching(name, { [prop]: text })).toEqual({});
            }

            expect(propsReaching(name, { [prop]: 'expand' })).toEqual({
                [prop]: 'expand',
            });
        },
    );

    it('reads a name every object has inside a value as data', () => {
        expect(
            propsReaching('YAxis', {
                domain: ['dataMin', 'constructor'],
                tick: { textAnchor: 'constructor', fontSize: 12 },
            }),
        ).toEqual({
            domain: ['dataMin', 'constructor'],
            tick: { fontSize: 12 },
        });
    });

    it('hands Recharts the chart data through sanitizeChartData', () => {
        const rows = [{ v: 1, onClick: leak }];
        const data = propsReaching('BarChart', { data: rows }).data;

        expect(data).toEqual([{ v: 1 }]);
        expect(data).toBe(sanitizeChartData(rows));
        expect(propsReaching('Pie', { data: 'rows' })).toEqual({});
    });
});

describe('widget functions', () => {
    it('wraps a key function, once per function', () => {
        const total = (row: Props) => row.v;
        const first = propsReaching('Bar', { dataKey: total }).dataKey;
        const second = propsReaching('Bar', { dataKey: total }).dataKey;

        expect(typeof first).toBe('function');
        expect(first).not.toBe(total);
        expect(second).toBe(first);
        expect(wrapWidgetFunction(total, 'key')).toBe(first);
        expect(wrapWidgetFunction(total, 'tickText')).not.toBe(first);
    });

    it('drops a formatter that is not a function', () => {
        expect(
            propsReaching('Tooltip', { formatter: 'x', labelFormatter: {} }),
        ).toEqual({});
    });

    it('hands the widget function frozen copies of its arguments, as a plain call', () => {
        const seen: unknown[][] = [];
        const receivers: unknown[] = [];
        const formatter = wrapWidgetFunction(function (
            this: unknown,
            ...args: unknown[]
        ) {
            receivers.push(this);
            seen.push(args);

            return 'ok';
        }, 'tooltipValue');
        const entry = {
            value: 1,
            payload: { v: 1, onClick: leak },
            formatter: leak,
            node: createElement('div'),
            when: new Date(0),
            target: document.body,
        };

        expect(formatter(1, 'Gasto', entry, 0, [entry])).toBe('ok');
        expect(receivers).toEqual([undefined]);

        const [value, name, copy, index, payload] = seen[0] as [
            number,
            string,
            Props,
            number,
            Props[],
        ];

        expect([value, name, index]).toEqual([1, 'Gasto', 0]);
        expect(copy).not.toBe(entry);
        expect(copy).toEqual({
            value: 1,
            payload: { v: 1 },
            when: new Date(0),
        });
        expect(Object.isFrozen(copy)).toBe(true);
        expect(Object.isFrozen(copy.payload)).toBe(true);
        expect(Object.isFrozen(copy.when)).toBe(true);
        expect(payload[0]).toEqual(copy);
        expect(Object.isFrozen(payload)).toBe(true);
    });

    it('hands a clean row back as it is', () => {
        const rows = sanitizeChartData([{ v: 1 }, { v: 2 }])!;
        const seen: unknown[] = [];
        const key = wrapWidgetFunction((row: unknown) => {
            seen.push(row);

            return 1;
        }, 'key');

        rows.forEach((row) => key(row));

        expect(seen[0]).toBe(rows[0]);
        expect(seen[1]).toBe(rows[1]);
    });

    it('hands a row that holds a date as a new copy each time, with dates of its own', () => {
        const rows = sanitizeChartData([
            { v: 1, when: new Date(5), parts: [{ at: new Date(6) }] },
        ])!;
        const row = rows[0] as { when: Date; parts: [{ at: Date }] };
        const seen: { when: Date; parts: [{ at: Date }] }[] = [];
        const key = wrapWidgetFunction((given: unknown) => {
            seen.push(given as (typeof seen)[number]);

            return 1;
        }, 'key');

        key(row);
        key(row);

        expect(seen[0]).toEqual(row);
        expect(seen[0]).not.toBe(row);
        expect(seen[1]).not.toBe(seen[0]);
        expect(seen[0].when).not.toBe(row.when);
        expect(seen[0].parts[0].at).not.toBe(row.parts[0].at);
        expect(seen[1].when).not.toBe(seen[0].when);
    });

    it('reads the dates a key function answers into dates of its own', () => {
        const [row] = sanitizeChartData([{ when: new Date(5) }])! as [
            { when: Date },
        ];
        const held = Object.freeze(new Date(7));
        const given: Date[] = [];
        const answerGiven = wrapWidgetFunction((copy: unknown) => {
            given.push((copy as { when: Date }).when);

            return (copy as { when: Date }).when;
        }, 'key');
        const answerHeld = wrapWidgetFunction(() => [held, held], 'key');

        const fromGiven = answerGiven(row) as Date;
        const [low, high] = answerHeld(row) as [Date, Date];
        const again = answerHeld(row) as [Date, Date];

        expect(fromGiven.getTime()).toBe(5);
        expect(fromGiven).not.toBe(given[0]);
        expect(fromGiven).not.toBe(row.when);
        expect([low.getTime(), high.getTime()]).toEqual([7, 7]);
        expect(low).not.toBe(held);
        expect(again[0]).not.toBe(low);
    });

    it('lets what the widget function throws go on up', () => {
        const key = wrapWidgetFunction(() => {
            throw new Error('broken');
        }, 'key');

        expect(() => key({ v: 1 })).toThrow('broken');
    });

    it.each([
        ['a number', 3, 3],
        ['text', 'a', 'a'],
        ['a range', [1, 4], [1, 4]],
        ['a date', new Date(5), new Date(5)],
        ['a function', leak, undefined],
        ['an element', createElement('b'), undefined],
        ['a range with a function', [1, leak], [1, undefined]],
    ])('a key function answers a value: %s', (_, answer, expected) => {
        const read = wrapWidgetFunction(() => answer, 'key')({ v: 1 });

        expect(read).toEqual(expected);

        if (typeof read === 'object' && read !== null) {
            expect(Object.isFrozen(read)).toBe(true);
            expect(read).not.toBe(answer);
        }
    });

    it.each(['tickText', 'tooltipLabel', 'legendText'] as const)(
        '%s answers text, or else the value it was given',
        (treatment) => {
            const toString = vi.fn(() => 'url(https://evil.test/x)');

            for (const [answer, expected] of [
                ['Ene', 'Ene'],
                [3, 3],
                [createElement('b'), 'raw'],
                [{ toString, valueOf: toString }, 'raw'],
                [null, 'raw'],
                [undefined, 'raw'],
            ] as const) {
                expect(
                    wrapWidgetFunction(() => answer, treatment)('raw', 0),
                ).toBe(expected);
            }

            expect(
                wrapWidgetFunction(() => undefined, treatment)({ a: 1 }),
            ).toBe('');
            expect(toString).not.toHaveBeenCalled();
        },
    );

    it('a tooltip formatter answers text, a pair of texts or nothing', () => {
        const toString = vi.fn(() => 'x');
        const answer = (value: unknown) =>
            wrapWidgetFunction(() => value, 'tooltipValue')(42, 'Gasto');

        expect(answer('42 €')).toBe('42 €');
        expect(answer(null)).toBeNull();
        expect(answer(undefined)).toBeNull();
        expect(answer(['42 €', 'Gasto'])).toEqual(['42 €', 'Gasto']);
        expect(Object.isFrozen(answer(['42 €', 'Gasto']))).toBe(true);
        expect(answer([{ toString }, createElement('b')])).toEqual([
            undefined,
            undefined,
        ]);
        expect(answer(['a', 'b', 'c'])).toBe('42');
        expect(answer(createElement('b'))).toBe('42');
        expect(answer({ toString })).toBe('42');
        expect(answer(Object.defineProperty(['a'], 0, { get: toString }))).toBe(
            '42',
        );
        expect(toString).not.toHaveBeenCalled();
    });
});

describe('children', () => {
    function cellsReaching(name: string, children: unknown): ReactElement[] {
        const props = propsReaching(name, { dataKey: 'v', children });

        return (props.children ?? []) as ReactElement[];
    }

    it.each(['Pie', 'Bar'])(
        'rebuilds the registry cells <%s> reads, with their listed props',
        (name) => {
            const Cell = boundary.Cell;
            const Mine = function Cell() {
                return null;
            };
            const cells = cellsReaching(name, [
                createElement(Cell, {
                    key: 'a',
                    fill: 'red',
                    onClick: leak,
                    ref: leak,
                    strokeWidth: { toString: leak },
                }),
                createElement(Mine, { key: 'b', fill: 'blue', onClick: leak }),
                createElement(Fragment, {
                    key: 'c',
                    children: [[createElement(Cell, { fill: 'green' })]],
                }),
                createElement('path', { key: 'd', onClick: leak }),
                'text',
                null,
                { type: Cell, props: { fill: 'black' } },
            ]);

            expect(cells.map((cell) => cell.type)).toEqual([
                standIns.Cell,
                standIns.Cell,
            ]);
            expect(cells.map((cell) => cell.props)).toEqual([
                { fill: 'red', strokeWidth: {} },
                { fill: 'green' },
            ]);
        },
    );

    it('gives <Pie> no children when it has no cells', () => {
        expect(
            propsReaching('Pie', {
                dataKey: 'v',
                children: createElement('path', { onClick: leak }),
            }),
        ).toEqual({ dataKey: 'v' });
    });

    it('passes the children of a container on, and gives other components none', () => {
        const children = createElement(boundary.Bar, { dataKey: 'v' });

        expect(propsReaching('BarChart', { children }).children).toBe(children);
        expect(
            propsReaching('ResponsiveContainer', { children }).children,
        ).toBe(children);
        expect(propsReaching('Line', { children })).toEqual({});
        expect(propsReaching('XAxis', { children })).toEqual({});
    });

    it('draws nothing for a registry cell on its own', () => {
        const { container } = render(
            createElement(boundary.Cell, { fill: 'red' }),
        );

        expect(container).toBeEmptyDOMElement();
        expect(drawn.size).toBe(0);
    });
});
