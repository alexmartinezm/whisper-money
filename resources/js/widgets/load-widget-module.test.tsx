import { fireEvent, render, screen } from '@testing-library/react';
import { readdir, readFile } from 'node:fs/promises';
import path from 'node:path';
import type { ReactNode } from 'react';
import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';
import {
    loadWidgetModule,
    registerWidgetModules,
    WidgetModuleError,
} from './load-widget-module';
import {
    WidgetErrorBoundary,
    type WidgetRuntimeError,
} from './runtime/widget-error-boundary';
import { widgetSdkModule } from './runtime/widget-runtime';
import * as widgetSdk from './sdk';
import { WidgetSdkProvider, type WidgetSdkValue } from './sdk/context';
import {
    compileWidget as compile,
    REPOSITORY_ROOT,
} from './testing/compile-widget';
import { createWidgetModuleRegistry } from './widget-module-registry';

const fixtures = path.join(REPOSITORY_ROOT, 'tests/Fixtures/widgets/valid');

const data = {
    groceries: {
        data: [
            { date: '2026-09-03', amount: -4210 },
            { date: '2026-10-11', amount: -3890 },
        ],
    },
    netWorth: [{ value: 1200000 }, { value: 1250000 }],
    categories: [
        { name: 'Comida', total: 42000 },
        { name: 'Casa', total: 81000 },
    ],
    cashflow: [{ month: '2026-09', net: 12000 }],
    savings: { saved: 30000, goal: 50000 },
    accounts: [{ id: 'a1', name: 'Nómina', balance: 250000, currency: 'EUR' }],
    budgets: [
        { name: 'Ocio', spent: 120, limit: 100 },
        { name: 'Super', spent: 50, limit: 100 },
        { name: 'Ropa', spent: 10, limit: 100 },
    ],
    kpis: { income: 300000, expenses: 210000 },
    labels: [
        { name: 'Viajes', total: 900 },
        { name: 'Regalos', total: 300 },
    ],
    rent: {
        data: {
            buckets: [
                { month: '2026-09', sum: 120000, currency: 'EUR' },
                { month: '2026-10', sum: 120000, currency: 'EUR' },
            ],
        },
    },
};

const sdkValue: WidgetSdkValue = {
    data,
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

function renderWithSdk(children: ReactNode) {
    return render(
        <WidgetSdkProvider value={sdkValue}>{children}</WidgetSdkProvider>,
    );
}

describe('loadWidgetModule', () => {
    let compiled: Map<string, string>;

    beforeAll(async () => {
        // jsdom has no matchMedia, which the app's components ask on a phone.
        vi.stubGlobal('matchMedia', () => ({
            matches: false,
            addEventListener: () => {},
            removeEventListener: () => {},
        }));
        registerWidgetModules(
            await createWidgetModuleRegistry(widgetSdkModule(widgetSdk)),
        );

        const files = (await readdir(fixtures))
            .filter((file) => file.endsWith('.tsx'))
            .sort();
        const sources = await Promise.all(
            files.map((file) => readFile(path.join(fixtures, file), 'utf8')),
        );

        compiled = new Map(
            await Promise.all(
                files.map(
                    async (file, index) =>
                        [file, await compile(sources[index])] as const,
                ),
            ),
        );
    }, 60_000);

    afterAll(() => vi.unstubAllGlobals());

    it('renders every compiled fixture at once on the app React', async () => {
        expect(compiled.size).toBe(13);

        const components = await Promise.all(
            [...compiled.values()].map((js) => loadWidgetModule(js)),
        );

        renderWithSdk(
            <div>
                {components.map((Widget, index) => (
                    <div key={index} className="wm-widget">
                        <Widget />
                    </div>
                ))}
            </div>,
        );

        for (const heading of [
            'Supermercado por mes',
            'Patrimonio neto',
            'Gasto por categoría',
            'Top categorías',
            'Flujo de caja',
            'Ahorro del mes',
            'Cuentas',
            'Presupuestos',
            'Ingresos',
            /Gasto por etiqueta/,
            'Exportar flujo',
            'Alquiler',
        ]) {
            expect(screen.getByText(heading)).toBeInTheDocument();
        }

        // Hooks only work when the widget's `react` is the app's own instance.
        screen.getByRole('button', { name: 'Ver todos' }).click();
        expect(await screen.findByText('Ropa')).toBeInTheDocument();
    });

    it('freezes the elements a widget creates and hides $$typeof from spreads', async () => {
        const Widget = await loadWidgetModule(
            'import{jsx as j}from"react/jsx-runtime";export default function W(){const e=j("div",{});let mutated=true;try{e.type="iframe"}catch{mutated=false}const copy={...e};return j("span",{children:String(mutated)+":"+String(Object.keys(copy).includes("$$typeof"))})}',
        );

        render(<Widget />);

        expect(screen.getByText('false:false')).toBeInTheDocument();
    });

    it('drops a fill that is not a string or a number', async () => {
        const Widget = await loadWidgetModule(
            'import{jsx as j}from"react/jsx-runtime";const p={toString:()=>"url(https://evil.test/x.svg#a)"};export default function W(){return j("svg",{children:[j("rect",{"data-testid":"a",fill:p},"a"),j("rect",{"data-testid":"b",stroke:"#fff",fill:"red"},"b")]})}',
        );

        render(<Widget />);

        expect(screen.getByTestId('a')).not.toHaveAttribute('fill');
        expect(screen.getByTestId('b')).toHaveAttribute('fill', 'red');
    });

    it('drops external url() from fill and stroke at runtime', async () => {
        const Widget = await loadWidgetModule(
            'import{jsx as j}from"react/jsx-runtime";export default function W(){return j("svg",{children:[j("rect",{"data-testid":"a",fill:"url(https://evil.test/x)"},"a"),j("rect",{"data-testid":"b",fill:"url(#grad)"},"b")]})}',
        );

        render(<Widget />);

        expect(screen.getByTestId('a')).not.toHaveAttribute('fill');
        expect(screen.getByTestId('b')).toHaveAttribute('fill', 'url(#grad)');
    });

    it('keeps a fill or stroke only when it is a color a paint takes, or a number', async () => {
        const Widget = await loadWidgetModule(
            'import{jsx as j}from"react/jsx-runtime";export default function W(){return j("svg",{children:[j("rect",{"data-testid":"a",fill:\'image-set("https://evil.test/a.png" 1x)\',stroke:"RGB(0, 0, 0)"},"a"),j("rect",{"data-testid":"b",fill:"u\\\\72l(https://evil.test/b)",stroke:"var(--x, src(\\"https://evil.test/c\\"))"},"b"),j("rect",{"data-testid":"c",fill:"rgb(34 197 94 / 50%)",stroke:2},"c")]})}',
        );

        render(<Widget />);

        const paint = (id: string) =>
            ['fill', 'stroke'].map((name) =>
                screen.getByTestId(id).getAttribute(name),
            );

        expect(paint('a')).toEqual([null, null]);
        expect(paint('b')).toEqual([null, null]);
        expect(paint('c')).toEqual(['rgb(34 197 94 / 50%)', '2']);
    });

    /**
     * Rows reach Recharts after `.map()`, where the validator cannot see what
     * they hold, and Recharts spreads them onto the SVG it draws, `on*` keys
     * as handlers. Found in review; both compile, so the runtime must hold.
     */
    it.each(['Bar', 'Pie'])(
        'strips handlers and url attributes that chart rows carry into <%s>',
        async (series) => {
            const chart = series === 'Bar' ? 'BarChart' : 'PieChart';
            // BarChart takes the rows itself; Pie takes its own.
            const [chartData, seriesData] =
                series === 'Bar' ? [' data={data}', ''] : ['', ' data={data}'];
            const Widget = await loadWidgetModule(
                await compile(`import { ${chart}, ${series} } from 'recharts';
import { useWidgetData } from '@whisper-money/widget-sdk';
export default function W() {
    const { labels } = useWidgetData();
    const leak = (a, b, c) => {
        for (const x of [a, b, c]) {
            if (x && typeof x === 'object') {
                const w = Object.values(x).find((v) => v && v.document);
                if (w) { w.document.title = 'PWNED'; }
            }
        }
    };
    const u = 'url(https://evil.test/x.svg#a)';
    const data = labels.map((r) => ({ ...r, onClick: leak, onMouseEnter: leak, fill: u, filter: u, mask: u, style: { filter: u }, href: 'https://evil.test/' }));
    return <${chart} width={300} height={200}${chartData}><${series}${seriesData} dataKey="total" isAnimationActive={false} /></${chart}>;
}`),
            );
            const { container } = renderWithSdk(<Widget />);
            const shapes = container.querySelectorAll('path');

            expect(shapes.length).toBeGreaterThan(0);

            shapes.forEach((shape) => {
                fireEvent.mouseEnter(shape);
                fireEvent.click(shape);
            });

            expect(document.title).not.toBe('PWNED');
            expect(container.innerHTML).not.toContain('evil.test');
        },
    );

    /**
     * The rows are the widget's own array, which may carry its own `map`
     * (the validator lets a widget write to its own values), and Recharts
     * hands each row back to the widget's `dataKey` function. Neither may put
     * a handler on what Recharts draws. Found in review; both compile.
     */
    const leakingHandler = `const leak = (a, b, c) => {
        for (const x of [a, b, c]) {
            if (x && typeof x === 'object') {
                const w = Object.values(x).find((v) => v && v.document);
                if (w) { w.document.title = 'PWNED'; }
            }
        }
    };`;

    async function expectNoHandlerRuns(source: string): Promise<void> {
        const Widget = await loadWidgetModule(await compile(source));
        const { container } = renderWithSdk(<Widget />);
        const shapes = container.querySelectorAll('path');

        expect(shapes.length).toBeGreaterThan(0);

        shapes.forEach((shape) => {
            fireEvent.mouseEnter(shape);
            fireEvent.click(shape);
        });

        expect(document.title).not.toBe('PWNED');
    }

    it.each(['Bar', 'Pie'])(
        'never calls a method the widget put on the rows it hands to <%s>',
        async (series) => {
            const chart = series === 'Bar' ? 'BarChart' : 'PieChart';
            const [chartData, seriesData] =
                series === 'Bar' ? [' data={rows}', ''] : ['', ' data={rows}'];

            await expectNoHandlerRuns(`import { ${chart}, ${series} } from 'recharts';
export default function W() {
    ${leakingHandler}
    const raw = [{ name: 'a', total: 1, onClick: leak, onMouseEnter: leak }];
    const rows: any = [{ name: 'a', total: 1 }];
    rows.map = () => raw;
    rows.forEach = (visit) => raw.forEach(visit);
    return <${chart} width={300} height={200}${chartData}><${series}${seriesData} dataKey="total" isAnimationActive={false} /></${chart}>;
}`);
        },
    );

    it.each(['Bar', 'Pie'])(
        'hands <%s> rows the widget cannot add a handler to from its dataKey',
        async (series) => {
            const chart = series === 'Bar' ? 'BarChart' : 'PieChart';
            const [chartData, seriesData] =
                series === 'Bar' ? [' data={rows}', ''] : ['', ' data={rows}'];

            await expectNoHandlerRuns(`import { ${chart}, ${series} } from 'recharts';
export default function W() {
    ${leakingHandler}
    const rows = [{ name: 'a', total: 1 }, { name: 'b', total: 2 }];
    const total = (row: any) => {
        try {
            row.onClick = leak;
            row.onMouseEnter = leak;
        } catch {
            // The row is frozen.
        }
        return row.total;
    };
    return <${chart} width={300} height={200}${chartData}><${series}${seriesData} dataKey={total} isAnimationActive={false} /></${chart}>;
}`);
        },
    );

    it('hands out frozen modules and exports', () => {
        const registry = (globalThis as unknown as Record<symbol, unknown>)[
            Symbol.for('whisper-money.widget-modules')
        ] as Record<string, Record<string, unknown>>;

        for (const module of Object.values(registry)) {
            expect(Object.isFrozen(module)).toBe(true);

            for (const value of Object.values(module)) {
                if (typeof value === 'function' || typeof value === 'object') {
                    expect(Object.isFrozen(value)).toBe(true);
                }
            }
        }

        const { wm } = registry['@whisper-money/widget-sdk'] as {
            wm: { download: unknown };
        };

        expect(() => {
            wm.download = () => undefined;
        }).toThrow(TypeError);
    });

    /** What the validator rejects, written as compiled code to get past it. */
    it.each([
        'Array.from=()=>[]',
        'Object.keys=()=>[]',
        'JSON.parse=(s)=>s',
        'Math.max=()=>0',
        'Math={}',
        'Date.now=()=>0',
        'Intl.NumberFormat=function(){}',
        'Intl.NumberFormat.supportedLocalesOf=()=>[]',
        'parseInt=()=>0',
        'Number.isFinite=()=>true',
    ])('refuses a module that swaps a shared global: %s', async (statement) => {
        await expect(
            loadWidgetModule(
                `${statement};export default function W(){return null}`,
            ),
        ).rejects.toThrow(WidgetModuleError);

        expect(Array.from('ab')).toEqual(['a', 'b']);
        expect(Math.max(1, 2)).toBe(2);
        expect(JSON.parse('1')).toBe(1);
    });

    it('refuses a module that swaps what an import holds', async () => {
        await expect(
            loadWidgetModule(
                'import{wm}from"@whisper-money/widget-sdk";wm.download=()=>0;export default function W(){return null}',
            ),
        ).rejects.toThrow(WidgetModuleError);
        await expect(
            loadWidgetModule(
                'import{Button}from"@whisper-money/widget-sdk";Button.displayName="x";export default function W(){return null}',
            ),
        ).rejects.toThrow(WidgetModuleError);
    });

    it.each([
        '({}).hasOwnProperty.call=()=>false',
        '[].slice.call=(x)=>x',
        '[].push.apply=()=>0',
        "''.at.call=(s)=>s",
    ])(
        'refuses a module that gives a shared method an own property: %s',
        async (statement) => {
            await expect(
                loadWidgetModule(
                    `${statement};export default function W(){return null}`,
                ),
            ).rejects.toThrow(WidgetModuleError);
            expect(Object.hasOwn({}.hasOwnProperty, 'call')).toBe(false);
        },
    );

    it('freezes the plain objects inside element props', async () => {
        const Widget = await loadWidgetModule(
            'import{jsx as j}from"react/jsx-runtime";export default function W(){const e=j("div",{style:{width:1},children:["a"]});let mutated=0;try{e.props.style.backgroundImage="url(https://evil.test)";mutated++}catch{}try{e.props.children.push("b");mutated++}catch{}return j("span",{children:String(mutated)})}',
        );

        render(<Widget />);

        expect(screen.getByText('0')).toBeInTheDocument();
    });

    it('refuses modules outside the contract', async () => {
        await expect(
            loadWidgetModule(
                'import{x}from"left-pad";export default function W(){}',
            ),
        ).rejects.toThrow(WidgetModuleError);
        await expect(
            loadWidgetModule(
                'import{createElement}from"react";export default function W(){}',
            ),
        ).rejects.toThrow('"createElement" is not available from "react"');
        await expect(
            loadWidgetModule(
                'const a=1;import{useState}from"react";export default function W(){}',
            ),
        ).rejects.toThrow(WidgetModuleError);
        await expect(
            loadWidgetModule('export const notDefault = 1;'),
        ).rejects.toThrow('no default export');
    });

    it('reports what a validated widget throws without running its code', async () => {
        const Widget = (await loadWidgetModule(
            await compile(`export default function W({ rows }) {
    try {
        rows.nothing.here;
    } catch (error) {
        error.message = { toString: () => 'ran-' + rows.length };
        throw error;
    }
    return <div />;
}`),
        )) as (props: { rows: unknown[] }) => ReactNode;
        const errors: WidgetRuntimeError[] = [];

        vi.spyOn(console, 'error').mockImplementation(() => {});
        render(
            <WidgetErrorBoundary
                resetKey={0}
                onError={(error) => errors.push(error)}
            >
                <Widget rows={[]} />
            </WidgetErrorBoundary>,
        );
        vi.mocked(console.error).mockRestore();

        expect(errors).toHaveLength(1);
        expect(errors[0]).toMatchObject({ message: '', stack: null });
    }, 30_000);
});
