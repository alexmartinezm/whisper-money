import * as appIcons from '@/lib/lucide-icons';
import { render, screen } from '@testing-library/react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeAll, describe, expect, it, vi } from 'vitest';
import {
    loadWidgetModule,
    registerWidgetModules,
    type WidgetModuleRegistry,
} from './load-widget-module';
import { sealComponent } from './runtime/seal-component';
import { widgetSdkModule } from './runtime/widget-runtime';
import * as widgetSdk from './sdk';
import { get } from './sdk/get';
import { SDK_COMPONENTS } from './validator/sdk-spec';
import { createWidgetModuleRegistry } from './widget-module-registry';

let registry: WidgetModuleRegistry;

type Jsx = (type: unknown, props: object) => object;

beforeAll(async () => {
    vi.stubGlobal('matchMedia', () => ({
        matches: false,
        addEventListener: () => {},
        removeEventListener: () => {},
    }));
    registry = await createWidgetModuleRegistry(widgetSdkModule(widgetSdk));
    registerWidgetModules(registry);
}, 60_000);

/** Every component of the registry, as `module:name`. */
function components(): [string, unknown][] {
    return [
        ...Object.entries(registry['lucide-react']).map(
            ([name, value]) =>
                [`lucide-react:${name}`, value] as [string, unknown],
        ),
        ...Object.entries(registry.recharts).map(
            ([name, value]) => [`recharts:${name}`, value] as [string, unknown],
        ),
        ...Object.keys(SDK_COMPONENTS).map(
            (name) =>
                [
                    `sdk:${name}`,
                    registry['@whisper-money/widget-sdk'][name],
                ] as [string, unknown],
        ),
    ];
}

function widgetElement(type: unknown, props: object = {}): object {
    return (registry['react/jsx-runtime'].jsx as Jsx)(type, props);
}

describe('registry components render only as tags', () => {
    it('are frozen types with nothing to list', () => {
        const all = components();

        expect(all.length).toBeGreaterThan(7000);

        for (const [name, component] of all) {
            expect(typeof component, name).toBe('object');
            expect(Object.isFrozen(component), name).toBe(true);
            expect(Object.keys(component as object), name).toEqual([]);
            expect(Object.values(component as object), name).toEqual([]);

            const element = widgetElement(component) as { type: unknown };

            expect(element.type, name).toBe(component);
            expect(
                Object.isFrozen((component as { render: unknown }).render),
                name,
            ).toBe(true);
        }
    });

    it('share one type between an icon and its aliases', () => {
        const icons = registry['lucide-react'];

        expect(icons.Wallet).toBe(icons.WalletIcon);
        expect(icons.Wallet).toBe(icons.LucideWallet);
    });

    it('keep the icon parts the app shares frozen', () => {
        const drawn = (
            appIcons.Wallet as unknown as {
                render: (
                    props: object,
                    ref: null,
                ) => {
                    type: { render: unknown };
                    props: { icon: { node: unknown[][] } };
                };
            }
        ).render({}, null);

        expect(Object.isFrozen(drawn.type)).toBe(true);
        expect(Object.isFrozen(drawn.type.render)).toBe(true);
        expect(Object.isFrozen(drawn.props.icon)).toBe(true);
        expect(Object.isFrozen(drawn.props.icon.node)).toBe(true);
        expect(Object.isFrozen(drawn.props.icon.node[0][1])).toBe(true);
    });

    it('draw an icon exactly as lucide does with the icon props', () => {
        const props = {
            className: 'h-4 w-4 text-muted-foreground',
            size: 18,
            strokeWidth: 1.5,
            title: 'Saldo',
            'aria-label': 'Saldo',
        };

        for (const name of ['Wallet', 'TrendingUp', 'Github', 'Chrome']) {
            const icons = appIcons as unknown as Record<string, never>;

            expect(
                renderToStaticMarkup(
                    widgetElement(
                        registry['lucide-react'][name],
                        props,
                    ) as never,
                ),
                name,
            ).toBe(
                renderToStaticMarkup(
                    (registry['react/jsx-runtime'].jsx as Jsx)(
                        icons[name],
                        props,
                    ) as never,
                ),
            );
        }
    });

    it('draw an icon with nothing but the icon props', () => {
        const markup = renderToStaticMarkup(
            widgetElement(registry['lucide-react'].Wallet, {
                className: 'h-4 w-4',
                href: '#elsewhere',
                onClick: () => {},
                'data-extra': 'x',
                icon: { node: [['circle', { key: 'a', r: '1' }]] },
                iconNode: [['circle', { key: 'a', r: '1' }]],
                color: 'red',
                style: { color: 'red' },
            }) as never,
        );

        expect(markup).toContain('lucide-wallet');
        expect(markup).not.toMatch(/href|data-extra|circle|red|style/);
    });

    it('draw only the icon, whatever props reach it', async () => {
        const Widget = await loadWidgetModule(
            'import{Wallet as e}from"lucide-react";import{jsx as t}from"react/jsx-runtime";export default function W(){return t(e,{}).type.render({icon:{node:[["foreignObject",{key:"a"}]]},iconNode:[["a",{key:"b",href:"#x"}]]},null)}',
        );

        render(
            <div data-testid="named-render">
                <Widget />
            </div>,
        );

        const html = screen.getByTestId('named-render').innerHTML;

        expect(html).toContain('lucide-wallet');
        expect(html).not.toMatch(/foreignObject|href/);
    });

    it('leave the icons of the page as they are', async () => {
        const Widget = await loadWidgetModule(
            'import{Wallet as e}from"lucide-react";import{jsx as t}from"react/jsx-runtime";export default function W(){let kept="kept";try{const i=t(e,{}).type.render({},null).type.render({},null).type;i.render=()=>null}catch{kept="refused"}return t("span",{children:kept})}',
        );

        render(<Widget />);

        expect(screen.getByText('refused')).toBeInTheDocument();

        render(
            <span data-testid="app-icon">
                <appIcons.TrendingUp />
            </span>,
        );

        expect(screen.getByTestId('app-icon').innerHTML).toContain(
            'lucide-trending-up',
        );
    });

    it('render only as tags', async () => {
        const Widget = await loadWidgetModule(
            'import{CardTitle as c}from"@whisper-money/widget-sdk";import{jsx as t}from"react/jsx-runtime";export default function W(){let kept="drawn";try{t(c,{}).type({})}catch{kept="refused"}return t("span",{children:kept})}',
        );

        render(<Widget />);

        expect(screen.getByText('refused')).toBeInTheDocument();
    });
});

describe('sealComponent', () => {
    it('draws the component with the props it reads, under a fixed name', () => {
        function Shown({ label }: { label?: unknown }) {
            return <b>{String(label)}</b>;
        }

        const Sealed = sealComponent(Shown, 'Shown', (props) => ({
            label: (props as { label?: unknown }).label,
        })) as never;

        render(
            <div data-testid="sealed">
                <Sealed label="ok" extra="no" />
            </div>,
        );

        expect(screen.getByTestId('sealed').innerHTML).toBe('<b>ok</b>');
        expect(Object.isFrozen(Shown)).toBe(true);
        expect(() => {
            (Sealed as { displayName: string }).displayName = 'other';
        }).toThrow(TypeError);
    });
});

describe('get()', () => {
    it('reads nothing from an element', () => {
        const element = widgetElement('div', { title: 'a' });

        expect(get(element, 'type')).toBeUndefined();
        expect(get(element, 'props')).toBeUndefined();
        expect(get({ type: 'expense' }, 'type')).toBe('expense');
    });

    it('refuses a field named render', () => {
        expect(get({ render: 1 }, 'render')).toBeUndefined();
    });
});

describe('an element a widget writes', () => {
    it('lists only its type, key, props and ref, and still renders', () => {
        const element = widgetElement('span', { children: 'shown' });

        // Production builds also list `ref`; development builds do not.
        expect(
            Object.keys(element)
                .filter((name) => name !== 'ref')
                .sort(),
        ).toEqual(['key', 'props', 'type']);

        render(element as never);

        expect(screen.getByText('shown')).toBeInTheDocument();
    });
});
