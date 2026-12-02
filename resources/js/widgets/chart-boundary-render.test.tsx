import { act, fireEvent, render } from '@testing-library/react';
import { Component, type ReactNode } from 'react';
import {
    afterAll,
    beforeAll,
    beforeEach,
    describe,
    expect,
    it,
    vi,
    type Mock,
} from 'vitest';
import { loadWidgetModule, registerWidgetModules } from './load-widget-module';
import { widgetSdkModule } from './runtime/widget-runtime';
import { sanitizeChartData } from './sanitize-chart-data';
import * as widgetSdk from './sdk';
import { WidgetSdkProvider, type WidgetSdkValue } from './sdk/context';
import { compileWidget } from './testing/compile-widget';
import {
    rechartsAttributeNames,
    rechartsEventNames,
} from './testing/recharts-attribute-names';
import {
    ROW_DATA_NAMES,
    ROW_PAINT_NAMES,
} from './validator/chart-attribute-names';
import {
    RECHARTS_COMPONENTS,
    type PropKind,
} from './validator/component-props';
import { createWidgetModuleRegistry } from './widget-module-registry';

/**
 * Recharts components as widgets get them from the registry, drawn by the
 * real Recharts in jsdom. Widgets that need the validator out of the way are
 * written as compiled code, or built from the registry's own JSX runtime the
 * way compiled code builds them: the boundary has to hold on its own.
 */

type Props = Record<string, unknown>;
type Jsx = (type: unknown, props: Props, key?: unknown) => ReactNode;

type Recorder = Mock<(...args: unknown[]) => unknown>;

interface Probe {
    /** Called by anything the chart must never run. */
    handler: Recorder;
    /** Records what a widget function was called with. */
    args: Recorder;
    /** Records each date a widget function changed. */
    touched: Recorder;
    /** The rows a widget declared, as it handed them to its chart. */
    kept: unknown;
    /** Which of a widget's functions acts on its arguments. */
    slot: string;
}

const REGISTRY_KEY = Symbol.for('whisper-money.widget-modules');

const rows = [
    { name: 'Ene', v: 10, w: 4, at: new Date(Date.UTC(2026, 0, 1)) },
    { name: 'Feb', v: 20, w: 6, at: new Date(Date.UTC(2026, 1, 1)) },
    { name: 'Mar', v: 15, w: 5, at: new Date(Date.UTC(2026, 2, 1)) },
];

const sdkValue: WidgetSdkValue = {
    data: {},
    state: { values: {} },
    env: {
        theme: 'light',
        width: '1/2',
        height: 'm',
        isCompact: false,
        privacyMode: false,
        currency: 'EUR',
        locale: 'es-ES',
    },
    accounts: {},
    categories: [],
    labels: [],
};

let recharts: Readonly<Record<string, unknown>>;
let jsx: Jsx;
let probe: Probe;

class CatchAll extends Component<{ children: ReactNode }, { failed: boolean }> {
    override state = { failed: false };

    static getDerivedStateFromError(): { failed: boolean } {
        return { failed: true };
    }

    override render(): ReactNode {
        return this.state.failed ? null : this.props.children;
    }
}

function draw(node: ReactNode) {
    return render(
        <WidgetSdkProvider value={sdkValue}>
            <CatchAll>{node}</CatchAll>
        </WidgetSdkProvider>,
    );
}

/** Hover, press and click everything the chart drew, legend included. */
function interact(container: HTMLElement): void {
    const targets = container.querySelectorAll(
        'path, rect, circle, text, li, .recharts-wrapper, .recharts-surface',
    );

    act(() => {
        targets.forEach((target) => {
            fireEvent.mouseEnter(target);
            fireEvent.mouseOver(target);
            fireEvent.mouseMove(target, { clientX: 100, clientY: 100 });
            fireEvent.mouseDown(target);
            fireEvent.mouseUp(target);
            fireEvent.click(target);
            fireEvent.touchStart(target);
            fireEvent.focus(target);
            fireEvent.keyDown(target, { key: 'ArrowRight' });
        });
    });
}

/** The text of the axis ticks the charts drew (each draws one axis). */
function xTicks(container: HTMLElement): (string | null)[] {
    return [
        ...container.querySelectorAll('.recharts-cartesian-axis-tick-value'),
    ].map((tick) => tick.textContent);
}

/**
 * How many times the probe's handler runs while a chart is drawn and used.
 * The widget's JSX runtime reads (and so runs the getters of) the props it
 * freezes when the elements are created, inside the widget; only what runs
 * from drawing on counts.
 */
function callsWhileDrawn(node: ReactNode): number {
    probe.handler.mockClear();

    const { container, unmount } = draw(node);

    interact(container);
    unmount();

    return probe.handler.mock.calls.length;
}

function el(name: string, props: Props, key?: string): ReactNode {
    return jsx(recharts[name], props, key);
}

/** A chart around `name`, with `props` on that component. */
function chartWith(name: string, props: Props): ReactNode {
    const size = { width: 400, height: 300 };
    const axes = (except: string) => [
        except === 'XAxis' ? null : el('XAxis', { dataKey: 'name' }, 'x'),
        except === 'YAxis' ? null : el('YAxis', {}, 'y'),
        except === 'Tooltip' ? null : el('Tooltip', { shared: false }, 't'),
        except === 'Legend' ? null : el('Legend', {}, 'l'),
    ];
    const series = (type: string, extra: Props = {}) =>
        el(type, { dataKey: 'v', isAnimationActive: false, ...extra }, 's');

    switch (name) {
        case 'ResponsiveContainer':
            return el('ResponsiveContainer', {
                width: 400,
                height: 300,
                ...props,
                children: el('BarChart', {
                    data: rows,
                    children: [...axes(''), series('Bar')],
                }),
            });
        case 'BarChart':
        case 'LineChart':
        case 'AreaChart':
            return el(name, {
                ...size,
                data: rows,
                ...props,
                children: [...axes(''), series(name.replace('Chart', ''))],
            });
        case 'PieChart':
            return el('PieChart', {
                ...size,
                ...props,
                children: [
                    el('Pie', pieProps({}), 'p'),
                    el('Tooltip', {}, 't'),
                    el('Legend', {}, 'l'),
                ],
            });
        case 'Pie':
            return el('PieChart', {
                ...size,
                children: [
                    el('Pie', pieProps(props), 'p'),
                    el('Tooltip', {}, 't'),
                    el('Legend', {}, 'l'),
                ],
            });
        case 'Cell':
            return el('PieChart', {
                ...size,
                children: el('Pie', {
                    ...pieProps({}),
                    children: rows.map((row) => el('Cell', props, row.name)),
                }),
            });
        case 'Bar':
        case 'Line':
        case 'Area':
            return el(name === 'Bar' ? 'BarChart' : `${name}Chart`, {
                ...size,
                data: rows,
                children: [...axes(''), series(name, props)],
            });
        default:
            return el('BarChart', {
                ...size,
                data: rows,
                children: [
                    ...axes(name),
                    series('Bar'),
                    el(
                        name,
                        name === 'XAxis'
                            ? { dataKey: 'name', ...props }
                            : props,
                        'c',
                    ),
                ],
            });
    }
}

function pieProps(props: Props): Props {
    return {
        data: rows,
        dataKey: 'v',
        nameKey: 'name',
        isAnimationActive: false,
        ...props,
    };
}

/**
 * Whether a value holds nothing a widget could call or change that anyone
 * else holds. A date keeps a time that can change, so a date is the
 * widget's own only when no call got it before: `dates` holds every date
 * handed over so far.
 */
function isInert(value: unknown, dates: Set<unknown>, depth = 0): boolean {
    if (typeof value === 'function' || typeof value === 'symbol') {
        return false;
    }

    if (typeof value !== 'object' || value === null) {
        return true;
    }

    if (depth > 12 || !Object.isFrozen(value)) {
        return false;
    }

    const prototype = Object.getPrototypeOf(value);

    if (prototype === Date.prototype) {
        if (dates.has(value)) {
            return false;
        }

        dates.add(value);

        return Reflect.ownKeys(value).length === 0;
    }

    if (
        prototype !== Object.prototype &&
        prototype !== Array.prototype &&
        prototype !== null
    ) {
        return false;
    }

    return Reflect.ownKeys(value).every((key) => {
        const descriptor = Object.getOwnPropertyDescriptor(value, key)!;

        return (
            'value' in descriptor && isInert(descriptor.value, dates, depth + 1)
        );
    });
}

/** Every date reachable from a value. */
function datesIn(value: unknown, found: Date[] = [], depth = 0): Date[] {
    if (value instanceof Date) {
        found.push(value);
    } else if (typeof value === 'object' && value !== null && depth < 12) {
        for (const item of Object.values(value)) {
            datesIn(item, found, depth + 1);
        }
    }

    return found;
}

/** Whether a value, or anything reachable from it, is a function. */
function holdsFunction(value: unknown, seen = new Set<unknown>()): boolean {
    if (typeof value === 'function') {
        return true;
    }

    if (typeof value !== 'object' || value === null || seen.has(value)) {
        return false;
    }

    seen.add(value);

    return Reflect.ownKeys(value).some((key) => {
        const descriptor = Object.getOwnPropertyDescriptor(value, key)!;

        return 'value' in descriptor
            ? holdsFunction(descriptor.value, seen)
            : true;
    });
}

function expectNoFunctionReceived(): void {
    expect(probe.args.mock.calls.length).toBeGreaterThan(0);

    for (const call of probe.args.mock.calls) {
        expect(holdsFunction(call[0])).toBe(false);
    }
}

function expectOnlyCopiesReceived(): void {
    const dates = new Set<unknown>();

    expect(probe.args.mock.calls.length).toBeGreaterThan(0);

    for (const call of probe.args.mock.calls) {
        for (const argument of call[0] as unknown[]) {
            expect(isInert(argument, dates)).toBe(true);
        }
    }
}

/** The compiled-code prelude of the raw widgets below. */
const PRELUDE =
    'import{jsx as j}from"react/jsx-runtime";import{BarChart,Bar,Cell,XAxis,YAxis,Tooltip,Legend,PieChart,Pie,LineChart,Line,AreaChart,Area}from"recharts";const p=globalThis.__chartProbe;const rows=[{name:"Ene",v:10},{name:"Feb",v:20}];const seen=(...a)=>{p.args(a);return "t"};';

async function drawRaw(body: string) {
    const Widget = await loadWidgetModule(`${PRELUDE}${body}`);
    const view = draw(<Widget />);

    interact(view.container);

    return view;
}

beforeAll(async () => {
    vi.stubGlobal('matchMedia', () => ({
        matches: false,
        addEventListener: () => {},
        removeEventListener: () => {},
    }));
    (globalThis as Record<string, unknown>).__chartProbe = {
        handler: (...args: unknown[]) => probe.handler(...args),
        args: (...args: unknown[]) => probe.args(...args),
        touched: (...args: unknown[]) => probe.touched(...args),
        keep: (value: unknown) => {
            probe.kept = value;
        },
        get slot() {
            return probe.slot;
        },
    };
    registerWidgetModules(
        await createWidgetModuleRegistry(widgetSdkModule(widgetSdk)),
    );

    const registry = (globalThis as unknown as Record<symbol, unknown>)[
        REGISTRY_KEY
    ] as Record<string, Readonly<Record<string, unknown>>>;

    recharts = registry.recharts;
    jsx = registry['react/jsx-runtime'].jsx as Jsx;
});

afterAll(() => vi.unstubAllGlobals());

beforeEach(() => {
    probe = {
        handler: vi.fn<(...args: unknown[]) => unknown>(),
        args: vi.fn<(...args: unknown[]) => unknown>(),
        touched: vi.fn<(...args: unknown[]) => unknown>(),
        kept: undefined,
        slot: '',
    };
});

describe('chart keys', () => {
    it.each([
        ['a path (1)', 'constructor.constructor'],
        ['a path (2)', 'constructor.prototype'],
        ['a path (3)', 'name.length'],
        ['an index', 'rows[0]'],
        ['a built-in name (1)', 'constructor'],
        ['a built-in name (2)', 'toString'],
        ['a built-in name (3)', 'valueOf'],
        ['a built-in name (4)', 'hasOwnProperty'],
        ['a built-in name (5)', '__proto__'],
    ])(
        'chart keys are plain names: with %s as a text key, widget functions receive copies only',
        async (_, key) => {
            const k = JSON.stringify(key);
            const { container } = await drawRaw(
                `export default function W(){return j(BarChart,{width:400,height:300,data:rows,children:[j(XAxis,{dataKey:${k},tickFormatter:seen},"x"),j(YAxis,{tickFormatter:seen},"y"),j(Tooltip,{formatter:seen,labelFormatter:seen,shared:false},"t"),j(Legend,{formatter:seen},"l"),j(Bar,{dataKey:${k},isAnimationActive:false},"a"),j(Bar,{dataKey:"v",isAnimationActive:false},"b")]})}`,
            );

            expect(container.querySelector('svg')).not.toBeNull();
            expectNoFunctionReceived();
        },
    );

    it.each([
        ['a path', 'constructor.constructor'],
        ['a built-in name (1)', 'constructor'],
        ['a built-in name (2)', 'toString'],
    ])(
        'pie name keys are plain names: with %s as the name key, widget functions receive copies only',
        async (_, key) => {
            const k = JSON.stringify(key);

            await drawRaw(
                `export default function W(){return j(PieChart,{width:400,height:300,children:[j(Pie,{data:rows,dataKey:"v",nameKey:${k},isAnimationActive:false},"p"),j(Tooltip,{formatter:seen,labelFormatter:seen},"t"),j(Legend,{formatter:seen},"l")]})}`,
            );

            expectNoFunctionReceived();
        },
    );

    it.each([
        ['a path (1)', 'constructor.constructor'],
        ['a path (2)', 'constructor.prototype'],
        ['a path (3)', 'name.length'],
        ['an index', 'rows[0]'],
        ['a built-in name (1)', 'constructor'],
        ['a built-in name (2)', 'toString'],
        ['a built-in name (3)', 'valueOf'],
        ['a built-in name (4)', 'hasOwnProperty'],
        ['a built-in name (5)', '__proto__'],
    ])(
        'chart keys are plain names: with %s as a text key, the chart draws neither that series nor axis values from it',
        async (_, key) => {
            const k = JSON.stringify(key);
            const { container } = await drawRaw(
                `export default function W(){return j(BarChart,{width:400,height:300,data:rows,children:[j(XAxis,{dataKey:${k}},"x"),j(Bar,{dataKey:${k},isAnimationActive:false},"a"),j(Bar,{dataKey:"v",isAnimationActive:false},"b")]})}`,
            );

            expect(xTicks(container)).toEqual(['0', '1']);
            expect(
                container.querySelectorAll('.recharts-bar-rectangle'),
            ).toHaveLength(2);
        },
    );

    it('chart keys are plain names: a key written with a character reference is read as the text it stands for', async () => {
        const Widget = await loadWidgetModule(
            await compileWidget(`import { Bar, BarChart, XAxis } from 'recharts';
const rows = [{ a: { b: 'X1' }, v: 1 }, { a: { b: 'X2' }, v: 2 }];
export default function W() {
    return (
        <BarChart width={400} height={300} data={rows}>
            <XAxis dataKey="a&#46;b" />
            <Bar dataKey="v" isAnimationActive={false} />
        </BarChart>
    );
}`),
        );
        const { container } = draw(<Widget />);

        expect(xTicks(container)).toEqual(['0', '1']);
        expect(container.textContent).not.toContain('X1');
    }, 30_000);
});

describe('dates', () => {
    /**
     * A chart with a function of the widget in every place Recharts calls
     * one. Only the function `p.slot` names changes the dates it is given,
     * after answering.
     */
    const DATED_WIDGET = `import{jsx as j,Fragment as F}from"react/jsx-runtime";import{LineChart,Line,XAxis,Tooltip,Legend,PieChart,Pie}from"recharts";import{ChartTooltip}from"@whisper-money/widget-sdk";
const p=globalThis.__chartProbe;
const rows=[{day:new Date(1000),v:1,nest:{at:[new Date(5000)]}},{day:new Date(2000),v:2,nest:{at:[new Date(6000)]}}];
p.keep(rows);
const shift=(x,depth)=>{if(x instanceof Date){x.setTime(x.getTime()+86400000);p.touched(x);return}if(x===null||typeof x!=="object"||depth>12)return;for(const k of Object.keys(x))shift(x[k],depth+1)};
const m=(slot,answer)=>(...a)=>{const out=answer(...a);if(p.slot===slot)shift(a,0);return out};
const text=(x)=>x instanceof Date?"T"+x.getTime():typeof x==="number"||typeof x==="string"?String(x):"-";
export default function W(){return j(F,{children:[
j(LineChart,{width:400,height:300,data:rows,children:[j(XAxis,{dataKey:"day",tickFormatter:m("tickFormatter",text)},"x"),j(Tooltip,{formatter:m("Tooltip formatter",text),labelFormatter:m("Tooltip labelFormatter",text)},"t"),j(Line,{dataKey:m("dataKey",(row)=>row.v),isAnimationActive:false},"s")]},"line"),
j(PieChart,{width:400,height:300,children:[j(Pie,{data:rows,dataKey:"v",nameKey:m("nameKey",(row)=>row.day),isAnimationActive:false},"p"),j(Legend,{formatter:m("Legend formatter",text)},"l")]},"pie"),
j(LineChart,{width:400,height:300,data:rows,children:[j(XAxis,{dataKey:"day",tickFormatter:text},"x"),j(ChartTooltip,{valueFormatter:m("ChartTooltip valueFormatter",text),labelFormatter:m("ChartTooltip labelFormatter",text)},"t"),j(Line,{dataKey:(row)=>row.day,isAnimationActive:false},"s")]},"dates")]})}`;

    it.each([
        'dataKey',
        'nameKey',
        'tickFormatter',
        'Tooltip formatter',
        'Tooltip labelFormatter',
        'Legend formatter',
        'ChartTooltip valueFormatter',
        'ChartTooltip labelFormatter',
    ])(
        'a widget function gets dates of its own: what %s changes is not what the chart draws',
        async (slot) => {
            probe.slot = slot;

            // A source of its own, so each case loads a module of its own.
            const Widget = await loadWidgetModule(`${DATED_WIDGET}/*${slot}*/`);
            const first = draw(<Widget />);

            interact(first.container);
            first.unmount();

            const held = datesIn(sanitizeChartData(probe.kept));

            expect(probe.touched).toHaveBeenCalled();
            expect(held.map((date) => date.getTime())).toEqual([
                1000, 5000, 2000, 6000,
            ]);

            for (const [date] of probe.touched.mock.calls) {
                expect(held).not.toContain(date);
            }

            probe.slot = '';

            const { container } = draw(<Widget />);

            expect(xTicks(container)).toEqual([
                'T1000',
                'T2000',
                'T1000',
                'T2000',
            ]);
        },
    );

    it('a validated widget that changes the dates its key function gets draws the dates it declared', async () => {
        const Widget = await loadWidgetModule(
            await compileWidget(`import { Line, LineChart, XAxis } from 'recharts';
const rows = [
    { day: new Date(Date.UTC(2026, 0, 1)), total: 1 },
    { day: new Date(Date.UTC(2026, 0, 2)), total: 2 },
];
export default function W() {
    return (
        <LineChart width={400} height={300} data={rows}>
            <XAxis dataKey="day" tickFormatter={(day) => 'Y' + day.getUTCFullYear()} />
            <Line
                dataKey={(row) => {
                    row.day.setUTCFullYear(1999);
                    return row.total;
                }}
                isAnimationActive={false}
            />
        </LineChart>
    );
}`),
        );
        const { container } = draw(<Widget />);

        interact(container);

        expect(xTicks(container)).toEqual(['Y2026', 'Y2026']);
    }, 30_000);
});

describe('value props', () => {
    it.each(['constructor', 'toString', '__proto__', 'isPrototypeOf'])(
        'a text value is not a name every object has: stacked bars with stackOffset %s draw as with none',
        async (offset) => {
            const { container } = await drawRaw(
                `export default function W(){return j(BarChart,{width:400,height:300,data:rows,stackOffset:${JSON.stringify(offset)},children:[j(XAxis,{dataKey:"name"},"x"),j(Bar,{dataKey:"v",stackId:"s",isAnimationActive:false},"a"),j(Bar,{dataKey:"v",stackId:"s",isAnimationActive:false},"b")]})}`,
            );

            expect(
                container.querySelectorAll('.recharts-bar-rectangle'),
            ).toHaveLength(4);
        },
    );
});

describe('paint', () => {
    it('paint text holds no CSS escape: a series and its cells draw without such a fill', async () => {
        const fills = [
            '"\\\\75 rl(https://evil.test/p.svg#a)"',
            '"u\\\\72l(https://evil.test/p.svg#a)"',
        ];
        const { container } = await drawRaw(
            `export default function W(){return j(BarChart,{width:400,height:300,data:rows,children:[j(XAxis,{dataKey:"name"},"x"),j(Bar,{dataKey:"v",fill:${fills[0]},stroke:${fills[1]},isAnimationActive:false},"a"),j(Bar,{dataKey:"v",isAnimationActive:false,children:[j(Cell,{fill:${fills[0]}},"c"),j(Cell,{fill:${fills[1]},stroke:${fills[0]}},"d")]},"b")]})}`,
        );

        expect(
            container.querySelectorAll('.recharts-bar-rectangle'),
        ).toHaveLength(4);
        expect(container.innerHTML).not.toContain('evil.test');
    });
});

/** Every attribute of the drawn chart whose value mentions evil.test. */
function attributesWithMarker(container: HTMLElement): string[] {
    return [...container.querySelectorAll('*')].flatMap((element) =>
        [...element.attributes]
            .filter((attribute) => attribute.value.includes('evil.test'))
            .map((attribute) => `<${element.tagName}> ${attribute.name}`),
    );
}

/** A Pie chart with `data`: the source of a list of rows. */
const PIE_WITH_DATA = (data: string): string =>
    `j(PieChart,{width:400,height:300,children:[j(Pie,{data:${data},dataKey:"v",nameKey:"name",isAnimationActive:false},"p"),j(Tooltip,{},"t"),j(Legend,{},"l")]})`;

/**
 * A Bar, a Line and an Area chart, a Pie chart with `data`, and a Pie drawn
 * from its cells alone, each from `data`: the source of a list of rows (for
 * the cells, each row is the props of one Cell, sized by its `strokeWidth`).
 */
const ROW_CHARTS: [string, (data: string) => string, string][] = [
    [
        'Line',
        (data) =>
            `j(LineChart,{width:400,height:300,data:${data},children:[j(XAxis,{dataKey:"name"},"x"),j(Line,{dataKey:"v",isAnimationActive:false},"s"),j(Tooltip,{},"t"),j(Legend,{},"l")]})`,
        '.recharts-line-curve',
    ],
    [
        'Area',
        (data) =>
            `j(AreaChart,{width:400,height:300,data:${data},children:[j(XAxis,{dataKey:"name"},"x"),j(Area,{dataKey:"v",isAnimationActive:false},"s"),j(Tooltip,{},"t"),j(Legend,{},"l")]})`,
        '.recharts-area-area',
    ],
    [
        'Bar',
        (data) =>
            `j(BarChart,{width:400,height:300,data:${data},children:[j(XAxis,{dataKey:"name"},"x"),j(Bar,{dataKey:"v",isAnimationActive:false},"b"),j(Tooltip,{},"t"),j(Legend,{},"l")]})`,
        '.recharts-bar-rectangle path',
    ],
    ['Pie', PIE_WITH_DATA, '.recharts-pie-sector path'],
    [
        'Pie with cells only',
        (data) =>
            `j(PieChart,{width:400,height:300,children:[j(Pie,{dataKey:"strokeWidth",isAnimationActive:false,children:${data}.map((row,i)=>j(Cell,row,"c"+i))},"p"),j(Tooltip,{},"t"),j(Legend,{},"l")]})`,
        '.recharts-pie-sector path',
    ],
];

/** The rows of `fields` for ROW_CHARTS, as source. */
function rowsWith(fields: Props): string {
    return JSON.stringify(
        ['Ene', 'Feb'].map((name, index) => ({
            name,
            v: index + 1,
            strokeWidth: index + 1,
            ...fields,
        })),
    );
}

async function drawRows(chart: (data: string) => string, fields: Props) {
    return drawRaw(
        `export default function W(){return ${chart(rowsWith(fields))}}`,
    );
}

/** Paint text a row may hold that is not a paint value. */
const NOT_PAINT = [
    'image-set("https://evil.test/a.png" 1x)',
    '-webkit-image-set("https://evil.test/b.png" 1x)',
    'src("https://evil.test/c.svg#m")',
    'u\\72l(https://evil.test/d.svg#m)',
    '\\75 rl(https://evil.test/e.svg#m)',
    'URL(https://evil.test/f.svg#m)',
    'url( https://evil.test/g.svg#m)',
    'url(/**/https://evil.test/h.svg#m)',
    'url("https://evil.test/i.svg#m")',
    'var(--color-chart-1, image-set("https://evil.test/j.png" 1x))',
    'RGB(0 0 0) image-set("https://evil.test/k.png" 1x)',
    'rgb(0 0 0 /* https://evil.test/l */)',
    "'https://evil.test/m'",
];

describe('row fields', () => {
    const ROW_PAINT = Object.keys(ROW_PAINT_NAMES);
    const attributeFields = Object.fromEntries(
        [
            ...rechartsAttributeNames(),
            ...rechartsEventNames(),
            'data-x',
            'aria-x',
        ]
            .filter(
                (name) =>
                    !ROW_PAINT.includes(name) && !ROW_DATA_NAMES.has(name),
            )
            .map((name) => [name, `image-set("https://evil.test/${name}" 1x)`]),
    );

    it.each(ROW_CHARTS)(
        'a row field named like an element attribute never reaches <%s>',
        async (_, chart, drawn) => {
            const { container } = await drawRows(chart, attributeFields);

            expect(container.querySelectorAll(drawn).length).toBeGreaterThan(0);
            expect(attributesWithMarker(container)).toEqual([]);
        },
    );

    it.each(ROW_CHARTS)(
        'a data name reaches <%s> as text, under its own name',
        async (_, chart, drawn) => {
            const { container } = await drawRows(
                chart,
                Object.fromEntries(
                    [...ROW_DATA_NAMES]
                        .filter((name) => name !== 'name' && name !== 'key')
                        .map((name) => [
                            name,
                            `image-set("https://evil.test/${name}" 1x)`,
                        ]),
                ),
            );

            expect(container.querySelectorAll(drawn).length).toBeGreaterThan(0);
            expect(
                attributesWithMarker(container)
                    .map((attribute) => attribute.split(' ')[1])
                    .filter((name) => !ROW_DATA_NAMES.has(name)),
            ).toEqual([]);
        },
    );

    it.each(ROW_CHARTS)(
        'a row paints only with paint values: <%s>',
        async (name, chart, drawn) => {
            // A Cell takes its numbers as values and its colors as paint.
            const fields =
                name === 'Pie with cells only' ? ['fill', 'stroke'] : ROW_PAINT;

            for (const text of NOT_PAINT) {
                const { container, unmount } = await drawRows(
                    chart,
                    Object.fromEntries(fields.map((field) => [field, text])),
                );

                expect(
                    container.querySelectorAll(drawn).length,
                ).toBeGreaterThan(0);
                expect(attributesWithMarker(container)).toEqual([]);
                unmount();
            }
        },
    );

    it('a pie keeps the paint of its rows and the text of their names', async () => {
        const fills = [
            'var(--color-chart-1)',
            '#ff0000',
            'rgb(0 0 0 / 50%)',
            'var(--color-chart-2, #fff)',
            'url(#g)',
        ];
        const data = JSON.stringify(
            fills.map((fill, index) => ({
                name: `C:\\docs (${index})`,
                v: index + 1,
                x: 'a (1)',
                y: 'b\\c',
                fill,
            })),
        );
        const { container } = await drawRaw(
            `export default function W(){return ${PIE_WITH_DATA(data)}}`,
        );

        expect(
            [...container.querySelectorAll('.recharts-pie-sector path')].map(
                (path) => path.getAttribute('fill'),
            ),
        ).toEqual(fills);
        expect(container.textContent).toContain('C:\\docs (4)');
    });

    it('text with a backslash and a parenthesis draws as it is, in ticks and legends', async () => {
        const { container } = await drawRaw(
            `const data=[{name:"C:\\\\docs (1)",v:1},{name:"plain (2)",v:2},{name:"back\\\\slash",v:3}];export default function W(){return j(BarChart,{width:400,height:300,data,children:[j(XAxis,{dataKey:"name",interval:0},"x"),j(Bar,{dataKey:"v",name:"Total \\\\ (EUR)",isAnimationActive:false},"b"),j(Legend,{},"l")]})}`,
        );

        expect(xTicks(container)).toEqual([
            'C:\\docs (1)',
            'plain (2)',
            'back\\slash',
        ]);
        expect(
            [...container.querySelectorAll('.recharts-legend-item-text')].map(
                (item) => item.textContent,
            ),
        ).toEqual(['Total \\ (EUR)']);
    });

    it('a validated widget draws no row field named like an element attribute', async () => {
        const Widget = await loadWidgetModule(
            await compileWidget(`import { Bar, BarChart, Pie, PieChart, XAxis } from 'recharts';
const rows = [
    { name: 'a', v: 1, mask: 'image-set("https://evil.test/a.png" 1x)', cursor: 'image-set("https://evil.test/c.png" 1x), auto' },
    { name: 'b', v: 2, mask: 'image-set("https://evil.test/b.png" 1x)', cursor: 'image-set("https://evil.test/d.png" 1x), auto' },
];
export default function W() {
    return (
        <div>
            <BarChart width={400} height={300} data={rows}>
                <XAxis dataKey="name" />
                <Bar dataKey="v" isAnimationActive={false} />
            </BarChart>
            <PieChart width={400} height={300}>
                <Pie data={rows} dataKey="v" nameKey="name" isAnimationActive={false} />
            </PieChart>
        </div>
    );
}`),
        );
        const { container } = draw(<Widget />);

        expect(
            container.querySelectorAll('.recharts-bar-rectangle'),
        ).toHaveLength(2);
        expect(attributesWithMarker(container)).toEqual([]);
    }, 30_000);
});

describe('rows Recharts builds itself', () => {
    it('a pie drawn from its cells hands the dataKey function frozen copies and draws no handler', async () => {
        await drawRaw(
            `const total=(row)=>{p.args([row]);try{row.onClick=p.handler;row.onMouseEnter=p.handler}catch{}return row.strokeWidth};export default function W(){return j(PieChart,{width:400,height:300,children:[j(Pie,{dataKey:total,isAnimationActive:false,children:[j(Cell,{fill:"red",strokeWidth:3},"a"),j(Cell,{fill:"blue",strokeWidth:5},"b")]},"p"),j(Tooltip,{formatter:seen},"t"),j(Legend,{formatter:seen},"l")]})}`,
        );

        expectOnlyCopiesReceived();
        expect(probe.handler).not.toHaveBeenCalled();
    });
});

describe('cells', () => {
    it.each(['Pie', 'Bar'])(
        'only the listed props of the registry Cell reach <%s>',
        async (series) => {
            const chart =
                series === 'Pie'
                    ? 'j(PieChart,{width:400,height:300,children:j(Pie,{data:rows,dataKey:"v",isAnimationActive:false,children:CELLS})})'
                    : 'j(BarChart,{width:400,height:300,data:rows,children:[j(XAxis,{dataKey:"name"},"x"),j(Bar,{dataKey:"v",isAnimationActive:false,children:CELLS},"b")]})';
            const cells =
                '[j(Cell,{fill:"red",onClick:p.handler,onMouseEnter:p.handler,onMouseDown:p.handler,ref:p.handler,href:"https://evil.test/"},"a"),j(Own,{fill:"blue",onClick:p.handler,onMouseEnter:p.handler,onMouseDown:p.handler},"b")]';
            const { container } = await drawRaw(
                `const Own=function Cell(){return null};export default function W(){return ${chart.replace('CELLS', cells)}}`,
            );

            expect(container.querySelectorAll('path').length).toBeGreaterThan(
                0,
            );
            expect(probe.handler).not.toHaveBeenCalled();
            expect(container.innerHTML).not.toContain('evil.test');
        },
    );
});

/**
 * Every way a widget may hand a component a function: as the value, inside
 * it, as its own methods or getters, or as an element.
 */
function valuesHoldingFunctions(): [string, () => unknown][] {
    const call = (...args: unknown[]) => probe.handler(...args);

    return [
        ['a function', () => call],
        ['a function in a list', () => [0, call, 'auto']],
        ['a function in an object', () => ({ top: 1, left: call })],
        [
            'a list with methods of its own',
            () =>
                Object.assign([0, 100], {
                    map: call,
                    toString: call,
                    valueOf: call,
                    then: call,
                    toJSON: call,
                    slice: call,
                }),
        ],
        [
            'an object with methods and getters of its own',
            () =>
                Object.defineProperty(
                    {
                        top: 1,
                        toString: call,
                        valueOf: call,
                        then: call,
                        toJSON: call,
                    },
                    'left',
                    { get: call, enumerable: true },
                ),
        ],
        ['an element', () => jsx(ProbeElement, {})],
    ];
}

function ProbeElement(props: Props): ReactNode {
    probe.handler(props);

    return null;
}

const CALLED_KINDS: ReadonlySet<PropKind> = new Set([
    'formatter',
    'dataKey' as PropKind,
]);

const listedProps = Object.entries(RECHARTS_COMPONENTS).flatMap(
    ([component, props]) =>
        Object.entries(props)
            .filter(
                ([prop, kind]) =>
                    prop !== 'key' &&
                    prop !== 'data' &&
                    !CALLED_KINDS.has(kind),
            )
            .map(([prop]) => [component, prop] as const),
);

describe('listed props', () => {
    it.each(listedProps)(
        'never calls a function or getter a widget hands <%s> in %s',
        (component, prop) => {
            const calls = valuesHoldingFunctions().map(([label, make]) => [
                label,
                callsWhileDrawn(chartWith(component, { [prop]: make() })),
            ]);

            expect(calls).toEqual(calls.map(([label]) => [label, 0]));
        },
    );
});

const UNLISTED = [
    'onClick',
    'onMouseEnter',
    'onMouseMove',
    'onMouseDown',
    'onAnimationStart',
    'onAnimationEnd',
    'onResize',
    'content',
    'shape',
    'label',
    'labelLine',
    'activeShape',
    'activeBar',
    'activeDot',
    'dot',
    'background',
    'customized',
    'itemSorter',
    'cursor',
    'tick',
    'formatter',
    'tickFormatter',
    'valueAccessor',
    'children',
    // Last: a ref Recharts cannot attach leaves React unable to draw the
    // charts of the tests after it.
    'ref',
];

const unlistedProps = UNLISTED.flatMap((prop) =>
    Object.entries(RECHARTS_COMPONENTS)
        .filter(
            ([component, props]) =>
                !Object.hasOwn(props, prop) &&
                !(prop === 'children' && /Chart|Container/.test(component)),
        )
        .map(([component]) => [component, prop] as const),
);

describe('unlisted props', () => {
    it.each(unlistedProps)(
        'only listed props reach <%s>: %s never runs',
        (component, prop) => {
            const calls = [
                (...args: unknown[]) => probe.handler(...args),
                jsx(ProbeElement, {}),
            ].map((value) =>
                callsWhileDrawn(chartWith(component, { [prop]: value })),
            );

            expect(calls).toEqual([0, 0]);
        },
    );
});

describe('widget functions', () => {
    const answers: [string, () => unknown][] = [
        ['an element', () => jsx(ProbeElement, {})],
        [
            'an object with methods of its own',
            () => ({
                toString: (...args: unknown[]) => probe.handler(...args),
                valueOf: (...args: unknown[]) => probe.handler(...args),
                [Symbol.toPrimitive]: (...args: unknown[]) =>
                    probe.handler(...args),
            }),
        ],
        [
            'a pair with methods of its own',
            () => [
                {
                    toString: (...args: unknown[]) => probe.handler(...args),
                },
                { valueOf: (...args: unknown[]) => probe.handler(...args) },
            ],
        ],
        [
            'a list with a getter',
            () =>
                Object.defineProperty([1, 2], 0, {
                    get: (...args: unknown[]) => probe.handler(...args),
                }),
        ],
    ];

    it.each(answers)(
        'what a widget function answers is read as a value: %s',
        (_, answer) => {
            const recordAndAnswer = (...args: unknown[]) => {
                probe.args(args);

                return answer();
            };

            for (const node of [
                el('BarChart', {
                    width: 400,
                    height: 300,
                    data: rows,
                    children: [
                        el(
                            'XAxis',
                            {
                                dataKey: 'name',
                                tickFormatter: recordAndAnswer,
                            },
                            'x',
                        ),
                        el('YAxis', { tickFormatter: recordAndAnswer }, 'y'),
                        el(
                            'Tooltip',
                            {
                                formatter: recordAndAnswer,
                                labelFormatter: recordAndAnswer,
                                shared: false,
                            },
                            't',
                        ),
                        el('Legend', { formatter: recordAndAnswer }, 'l'),
                        el(
                            'Bar',
                            { dataKey: 'v', isAnimationActive: false },
                            'b',
                        ),
                        el(
                            'Bar',
                            {
                                dataKey: recordAndAnswer,
                                isAnimationActive: false,
                            },
                            'c',
                        ),
                    ],
                }),
                el('PieChart', {
                    width: 400,
                    height: 300,
                    children: [
                        el('Pie', pieProps({ nameKey: recordAndAnswer }), 'p'),
                        el('Pie', pieProps({ dataKey: recordAndAnswer }), 'q'),
                        el(
                            'Tooltip',
                            {
                                formatter: recordAndAnswer,
                                labelFormatter: recordAndAnswer,
                            },
                            't',
                        ),
                        el('Legend', { formatter: recordAndAnswer }, 'l'),
                    ],
                }),
            ]) {
                const { container, unmount } = draw(node);

                interact(container);
                unmount();
            }

            expectOnlyCopiesReceived();
            expect(probe.handler).not.toHaveBeenCalled();
        },
    );
});

const MONTHS = `const rows = [
    { month: '2026-09', total: 4210, budget: 5000, fixed: 2000, variable: 90, low: 100, high: 400 },
    { month: '2026-10', total: 3890, budget: 5000, fixed: 2100, variable: 150, low: 200, high: 350 },
    { month: '2026-11', total: 4500, budget: 5000, fixed: 1900, variable: 120, low: 50, high: 500 },
];
const cats = [
    { name: 'Comida', total: 42000 },
    { name: 'Casa', total: 81000 },
    { name: 'Ocio', total: 12000 },
];
const COLORS = ['var(--color-chart-1)', 'var(--color-chart-2)', 'var(--color-chart-3)'];`;

/** Charts widgets draw today, each with what it must still show. */
const LEGITIMATE_CHARTS: [string, string, (container: HTMLElement) => void][] =
    [
        [
            'a pie and bars grouped by the type and the origin of API rows',
            `import { Bar, BarChart, Legend, Pie, PieChart, XAxis } from 'recharts';
const buckets = [
    { type: 'expense', currency: 'EUR', sum: 4200, count: 12, min: 100, max: 900 },
    { type: 'income', currency: 'EUR', sum: 5100, count: 2, min: 2000, max: 3100 },
];
const rules = [
    { id: 'rule-1', title: 'Rent', origin: 'user', priority: 2 },
    { id: 'rule-2', title: 'Salary', origin: 'ai', priority: 1 },
];
export default function W() {
    return (
        <div>
            <PieChart width={400} height={300}>
                <Pie data={buckets} dataKey="sum" nameKey="type" isAnimationActive={false} />
                <Legend />
            </PieChart>
            <BarChart width={400} height={300} data={buckets}>
                <XAxis dataKey="type" />
                <Bar dataKey="max" isAnimationActive={false} />
            </BarChart>
            <BarChart width={400} height={300} data={rules}>
                <XAxis dataKey="origin" />
                <Bar dataKey="priority" isAnimationActive={false} />
            </BarChart>
        </div>
    );
}`,
            (container) => {
                expect(
                    container.querySelectorAll('.recharts-pie-sector'),
                ).toHaveLength(2);
                expect(
                    [
                        ...container.querySelectorAll(
                            '.recharts-legend-item-text',
                        ),
                    ].map((item) => item.textContent),
                ).toEqual(['expense', 'income']);
                expect(xTicks(container)).toEqual([
                    'expense',
                    'income',
                    'user',
                    'ai',
                ]);
                expect(
                    container.querySelectorAll('.recharts-bar-rectangle'),
                ).toHaveLength(4);
                expect(container.querySelector('[id^="rule-"]')).toBeNull();
            },
        ],
        [
            'bars with axes, a tooltip and a legend that format',
            `import { Bar, BarChart, CartesianGrid, Legend, Tooltip, XAxis, YAxis } from 'recharts';
${MONTHS}
export default function W() {
    return (
        <BarChart width={400} height={300} data={rows}>
            <CartesianGrid vertical={false} strokeDasharray="3 3" />
            <XAxis dataKey="month" tickLine={false} tick={{ fontSize: 12 }} tickFormatter={(month) => \`M\${month.slice(5)}\`} />
            <YAxis domain={[0, 6000]} tickFormatter={(value) => \`\${value / 100} €\`} />
            <Tooltip shared={false} formatter={(value, name) => [\`\${value} €\`, \`S-\${name}\`]} labelFormatter={(label) => \`Mes \${label}\`} />
            <Legend formatter={(value) => \`L-\${value}\`} />
            <Bar dataKey="total" name="Gasto" fill="var(--color-chart-1)" radius={[4, 4, 0, 0]} isAnimationActive={false} />
        </BarChart>
    );
}`,
            (container) => {
                expect(
                    container.querySelectorAll('.recharts-bar-rectangle'),
                ).toHaveLength(3);
                expect(container.textContent).toContain('M10');
                expect(container.textContent).toContain('60 €');
                expect(container.textContent).toContain('L-Gasto');
                expect(container.textContent).toContain('S-Gasto');
            },
        ],
        [
            'stacked bars with cells',
            `import { Bar, BarChart, Cell, XAxis, YAxis } from 'recharts';
${MONTHS}
export default function W() {
    return (
        <BarChart width={400} height={300} data={rows}>
            <XAxis dataKey="month" />
            <YAxis />
            <Bar dataKey="fixed" stackId="a" fill="var(--color-chart-1)" isAnimationActive={false} />
            <Bar dataKey="variable" stackId="a" fill="var(--color-chart-2)" isAnimationActive={false}>
                {rows.map((row) => (
                    <Cell key={row.month} fill={row.variable > 100 ? 'var(--color-chart-3)' : 'var(--color-chart-4)'} />
                ))}
            </Bar>
        </BarChart>
    );
}`,
            (container) => {
                const fills = [
                    ...container.querySelectorAll(
                        '.recharts-bar-rectangle path',
                    ),
                ].map((path) => path.getAttribute('fill'));

                expect(fills).toEqual([
                    'var(--color-chart-1)',
                    'var(--color-chart-1)',
                    'var(--color-chart-1)',
                    'var(--color-chart-4)',
                    'var(--color-chart-3)',
                    'var(--color-chart-3)',
                ]);
            },
        ],
        [
            'lines on two axes with a reference line and a legend',
            `import { CartesianGrid, Legend, Line, LineChart, ReferenceLine, XAxis, YAxis } from 'recharts';
${MONTHS}
export default function W() {
    return (
        <LineChart width={400} height={300} data={rows}>
            <CartesianGrid strokeDasharray="3 3" />
            <XAxis dataKey="month" />
            <YAxis yAxisId="left" />
            <YAxis yAxisId="right" orientation="right" />
            <ReferenceLine y={4000} yAxisId="left" stroke="var(--color-chart-5)" label="Meta" />
            <Legend verticalAlign="top" iconType="circle" />
            <Line yAxisId="left" type="monotone" dataKey="total" stroke="var(--color-chart-1)" dot={false} isAnimationActive={false} />
            <Line yAxisId="right" type="step" dataKey="budget" stroke="var(--color-chart-2)" strokeDasharray="4 2" isAnimationActive={false} />
        </LineChart>
    );
}`,
            (container) => {
                expect(
                    container.querySelectorAll('.recharts-line-curve'),
                ).toHaveLength(2);
                expect(container.textContent).toContain('Meta');
                expect(container.textContent).toContain('budget');
            },
        ],
        [
            'an area with a gradient in a responsive container',
            `import { Area, AreaChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
${MONTHS}
export default function W() {
    return (
        <ResponsiveContainer width={400} height={300}>
            <AreaChart data={rows} margin={{ top: 10, right: 10, left: 0, bottom: 0 }}>
                <defs>
                    <linearGradient id="fillNet" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="5%" stopColor="var(--color-chart-1)" stopOpacity={0.4} />
                        <stop offset="95%" stopColor="var(--color-chart-1)" stopOpacity={0} />
                    </linearGradient>
                </defs>
                <XAxis dataKey="month" tickFormatter={(month) => month.slice(5)} />
                <YAxis domain={['dataMin', 'dataMax']} />
                <Tooltip labelFormatter={(label) => \`Mes \${label}\`} />
                <Area type="monotone" dataKey="total" stroke="var(--color-chart-1)" fill="url(#fillNet)" isAnimationActive={false} />
            </AreaChart>
        </ResponsiveContainer>
    );
}`,
            (container) => {
                expect(
                    container.querySelector('.recharts-area-area'),
                ).toHaveAttribute('fill', 'url(#fillNet)');
                expect(container.textContent).toContain('11');
            },
        ],
        [
            'a pie with data, cells, a tooltip and a legend that format',
            `import { Cell, Legend, Pie, PieChart, Tooltip } from 'recharts';
${MONTHS}
export default function W() {
    return (
        <PieChart width={400} height={300}>
            <Pie data={cats} dataKey="total" nameKey="name" innerRadius={40} outerRadius={80} paddingAngle={2} isAnimationActive={false}>
                {cats.map((category, index) => (
                    <Cell key={category.name} fill={COLORS.at(index)} />
                ))}
            </Pie>
            <Tooltip formatter={(value) => \`\${value} €\`} />
            <Legend formatter={(value) => value.toUpperCase()} />
        </PieChart>
    );
}`,
            (container) => {
                const fills = [
                    ...container.querySelectorAll('.recharts-pie-sector path'),
                ].map((path) => path.getAttribute('fill'));

                expect(fills).toEqual(COLORS_IN_TEST);
                expect(container.textContent).toContain('COMIDA');
                expect(container.textContent).toContain('Ocio : 12000 €');
            },
        ],
        [
            'a pie drawn from its cells alone',
            `import { Pie, PieChart, Cell } from 'recharts';
export default function W() {
    return (
        <PieChart width={400} height={300}>
            <Pie dataKey="strokeWidth" isAnimationActive={false}>
                <Cell fill="var(--color-chart-1)" strokeWidth={3} />
                <Cell fill="var(--color-chart-2)" strokeWidth={5} />
            </Pie>
        </PieChart>
    );
}`,
            (container) => {
                const fills = [
                    ...container.querySelectorAll('.recharts-pie-sector path'),
                ].map((path) => path.getAttribute('fill'));

                expect(fills).toEqual([
                    'var(--color-chart-1)',
                    'var(--color-chart-2)',
                ]);
            },
        ],
        [
            'ranges from a dataKey function',
            `import { Bar, BarChart, XAxis, YAxis } from 'recharts';
${MONTHS}
export default function W() {
    return (
        <BarChart width={400} height={300} data={rows}>
            <XAxis dataKey="month" />
            <YAxis />
            <Bar dataKey={(row) => [row.low, row.high]} fill="var(--color-chart-1)" isAnimationActive={false} />
        </BarChart>
    );
}`,
            (container) => {
                expect(
                    container.querySelectorAll('.recharts-bar-rectangle'),
                ).toHaveLength(3);
                expect(container.textContent).toContain('600');
            },
        ],
        [
            'a pie keyed by functions',
            `import { Legend, Pie, PieChart } from 'recharts';
${MONTHS}
export default function W() {
    return (
        <PieChart width={400} height={300}>
            <Pie data={cats} dataKey={(row) => row.total / 100} nameKey={(row) => row.name.toUpperCase()} fill="var(--color-chart-2)" isAnimationActive={false} />
            <Legend />
        </PieChart>
    );
}`,
            (container) => {
                expect(
                    container.querySelectorAll('.recharts-pie-sector'),
                ).toHaveLength(3);
                expect(container.textContent).toContain('OCIO');
            },
        ],
    ];

const COLORS_IN_TEST = [
    'var(--color-chart-1)',
    'var(--color-chart-2)',
    'var(--color-chart-3)',
];

describe('legitimate charts', () => {
    it.each(LEGITIMATE_CHARTS)(
        'still draws %s',
        async (_, source, expectDrawn) => {
            const Widget = await loadWidgetModule(await compileWidget(source));
            const { container } = draw(<Widget />);

            interact(container);
            expectDrawn(container);
        },
        30_000,
    );
});
