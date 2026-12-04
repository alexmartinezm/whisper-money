import { ShortcutLayerRoot } from '@/components/shortcuts/shortcut-layer';
import { PopoverOrDrawer } from '@/components/ui/adaptive-popover';
import { AlertDialog } from '@/components/ui/alert-dialog';
import { CommandDialog } from '@/components/ui/command';
import { Dialog } from '@/components/ui/dialog';
import { Drawer } from '@/components/ui/drawer';
import { Sheet } from '@/components/ui/sheet';
import {
    installBackClosesOverlays,
    useBackCloses,
} from '@/hooks/use-back-closes';
import { fireEvent, render, screen } from '@testing-library/react';
import { type ReactNode } from 'react';
import { jsx } from 'react/jsx-runtime';
import { Bar, BarChart } from 'recharts';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { widgetSdkModule } from '../runtime/widget-runtime';
import { insideTrustedClick } from '../testing/trusted-events';
import { FORBIDDEN_PROPERTY_NAMES } from '../validator/allowlist';
import { SDK_COMPONENTS, SDK_VALUES } from '../validator/sdk-spec';
import { ChartTooltipContent, safeColor } from './chart-tooltip';
import { type WidgetEnv, WidgetSdkProvider } from './context';
import { csvFilename, parseCsv, sanitizeCsvCell } from './download';
import {
    beginWidgetGesture,
    createWidgetFrameToken,
    endWidgetGesture,
} from './gesture';
import * as sdk from './index';

const env: WidgetEnv = {
    theme: 'light',
    width: '1/2',
    height: 'm',
    isCompact: false,
    privacyMode: false,
    currency: 'EUR',
    locale: 'es-ES',
};

function renderInWidget(
    children: ReactNode,
    overrides: Partial<WidgetEnv> = {},
) {
    return render(
        <WidgetSdkProvider
            value={{
                data: {},
                state: { values: {} },
                env: { ...env, ...overrides },
                accounts: {
                    a1: {
                        type: 'credit_card',
                        bankName: 'Banco Uno',
                        bankLogo: 'https://logos.example/uno.png',
                    },
                    a2: {
                        type: 'savings',
                        bankName: null,
                        bankLogo: 'javascript:alert(1)',
                    },
                },
                categories: [],
                labels: [],
            }}
        >
            {children}
        </WidgetSdkProvider>,
    );
}

describe('the SDK module', () => {
    it('exports exactly what the validator lets widgets import', () => {
        const contract = [...SDK_VALUES, ...Object.keys(SDK_COMPONENTS)].sort();

        expect(Object.keys(sdk).sort()).toEqual(contract);
        expect(Object.keys(widgetSdkModule(sdk)).sort()).toEqual(contract);
        expect(
            Object.values(widgetSdkModule(sdk)).every(
                (value) => value !== undefined,
            ),
        ).toBe(true);
    });

    it('hands widgets a frozen wm with download and open only', () => {
        expect(Object.keys(sdk.wm).sort()).toEqual(['download', 'open']);
        expect(Object.isFrozen(sdk.wm)).toBe(true);
    });

    it('never hands widgets the gesture gate', () => {
        const exported = Object.keys(sdk);

        for (const name of [
            'beginWidgetGesture',
            'beginWidgetCallbackGesture',
            'endWidgetGesture',
            'currentWidgetGesture',
            'noteWidgetActivation',
            'widgetActivationIsActive',
            'noteWidgetAction',
            'revokeWidgetActivation',
            'runWidgetCallback',
            'createWidgetFrameToken',
            'nativeEventOf',
            'useWidgetFrame',
            'useWidgetFrameGestures',
            // The interactive primitives' internals (upstream #1483).
            'useOpenWidgetGesture',
            'WidgetGestureHost',
            'isKeyThatClicks',
            'useWidgetCallback',
            'useUserOpenable',
            'PortalBoundary',
            'WidgetScope',
        ]) {
            expect(exported).not.toContain(name);
            expect(SDK_VALUES.has(name)).toBe(false);
            expect(Object.hasOwn(SDK_COMPONENTS, name)).toBe(false);
            expect(Object.keys(widgetSdkModule(sdk))).not.toContain(name);
        }
    });

    it('withholds the overlays a widget would control, and keeps the inline controls', () => {
        const module = widgetSdkModule(sdk);

        for (const name of [
            'Dialog',
            'DropdownMenu',
            'DropdownMenuTrigger',
            'DropdownMenuContent',
            'DropdownMenuItem',
            'DropdownMenuLabel',
            'DropdownMenuSeparator',
            'Popover',
            'PopoverTrigger',
            'PopoverContent',
        ]) {
            expect(Object.hasOwn(sdk, name), name).toBe(false);
            expect(Object.hasOwn(module, name), name).toBe(false);
            expect(Object.hasOwn(SDK_COMPONENTS, name), name).toBe(false);
        }

        for (const name of [
            'Tabs',
            'TabsContent',
            'Input',
            'Switch',
            'Select',
            'SelectItem',
            'Label',
        ]) {
            expect(typeof module[name], name).toBe('function');
        }
    });

    it('exports none of the modal roots nor the back-closes hook', () => {
        const modals: unknown[] = [
            Dialog,
            AlertDialog,
            Drawer,
            Sheet,
            CommandDialog,
            PopoverOrDrawer,
            ShortcutLayerRoot,
            useBackCloses,
            installBackClosesOverlays,
        ];

        for (const value of [
            ...Object.values(sdk),
            ...Object.values(widgetSdkModule(sdk)),
            ...Object.values(sdk.wm),
        ]) {
            expect(modals).not.toContain(value);
        }
    });
});

describe('get', () => {
    it('reads own properties by a computed key', () => {
        expect(sdk.get({ total: 12 }, 'total')).toBe(12);
        expect(sdk.get(['a', 'b'], 1)).toBe('b');
        expect(sdk.get({ progress: { target: 5 } }.progress, 'target')).toBe(5);
    });

    it('never reaches the prototype', () => {
        expect(sdk.get({}, 'toString')).toBeUndefined();
        expect(sdk.get({}, 'hasOwnProperty')).toBeUndefined();
        expect(sdk.get([], 'map')).toBeUndefined();
    });

    it.each([...FORBIDDEN_PROPERTY_NAMES].filter((name) => name !== 'target'))(
        'refuses %s, even as an own property',
        (key) => {
            const row = JSON.parse(`{"${key}": "x"}`) as object;

            expect(sdk.get(row, key)).toBeUndefined();
            expect(sdk.get({}, key)).toBeUndefined();
        },
    );

    it('refuses the keys React puts on DOM nodes, even as own properties', () => {
        for (const key of [
            '__reactFiber$x1',
            '__reactProps$x1',
            '_reactRootContainer',
        ]) {
            expect(sdk.get({ [key]: 'x' }, key)).toBeUndefined();
        }
    });

    it('returns undefined for anything that is not an object and a key', () => {
        expect(sdk.get(null, 'a')).toBeUndefined();
        expect(sdk.get('text', 'length')).toBeUndefined();
        expect(sdk.get({ a: 1 }, { toString: () => 'a' })).toBeUndefined();
    });
});

describe('formatMoney', () => {
    it('reads minor units as hundredths of every currency', () => {
        expect(sdk.formatMoney(123456, 'EUR', { locale: 'es-ES' })).toBe(
            '1.234,56\u202F€',
        );
        expect(sdk.formatMoney(500000, 'USD', { locale: 'en-US' })).toBe(
            '$5,000.00',
        );
    });

    it('writes signs and compact figures', () => {
        expect(
            sdk.formatMoney(1250, 'EUR', { locale: 'en-US', showSign: true }),
        ).toBe('+€12.50');
        expect(
            sdk.formatMoney(-1250, 'EUR', { locale: 'en-US', showSign: true }),
        ).toBe('-€12.50');
        expect(
            sdk.formatMoney(12345600, 'EUR', {
                locale: 'en-US',
                compact: true,
            }),
        ).toBe('€123.5K');
    });

    it('survives bad input instead of throwing', () => {
        expect(sdk.formatMoney('abc', 'EUR')).toBe('');
        expect(sdk.formatMoney(Number.NaN, 'EUR')).toBe('');
        expect(sdk.formatMoney(1250, 'EUR', { locale: 'not a locale!' })).toBe(
            '12.50',
        );
    });
});

describe('<Amount>', () => {
    it('formats in the widget currency and locale', () => {
        const { container } = renderInWidget(<sdk.Amount amount={123456} />);

        expect(container.textContent).toBe('1.234,56\u202F€');
    });

    it('masks the figure while privacy mode is on', () => {
        const { container } = renderInWidget(
            <sdk.Amount amount={123456} currency="USD" />,
            { privacyMode: true },
        );

        expect(container.textContent).not.toMatch(/\d/);
        expect(container.textContent).toContain('*.***,**');
    });
});

describe('<BankLogo>', () => {
    it('draws the bank logo of an account', () => {
        const { container } = renderInWidget(<sdk.BankLogo accountId="a1" />);

        expect(container.querySelector('img')).toHaveAttribute(
            'src',
            'https://logos.example/uno.png',
        );
    });

    it('falls back to the account type icon when the logo is not a safe URL', () => {
        const { container } = renderInWidget(<sdk.BankLogo accountId="a2" />);

        expect(container.querySelector('img')).toBeNull();
        expect(container.querySelector('svg')).not.toBeNull();
    });

    it('draws a generic bank for an id that is not the user’s', () => {
        const { container } = renderInWidget(
            <sdk.BankLogo accountId="__proto__" size={500} />,
        );
        const box = container.querySelector<HTMLElement>(
            '[data-slot="widget-bank-logo"]',
        );

        expect(container.querySelector('img')).toBeNull();
        expect(box?.style.width).toBe('96px');
    });
});

describe('UI primitives', () => {
    it('only forwards the props of their closed list', () => {
        const onClick = vi.fn();
        const Button = sdk.Button as unknown as (
            props: Record<string, unknown>,
        ) => ReactNode;

        renderInWidget(
            <Button
                variant="evil"
                onClick={onClick}
                asChild
                formAction="https://evil.test"
            >
                Go
            </Button>,
        );

        const button = screen.getByRole('button', { name: 'Go' });
        fireEvent.click(button);

        expect(button).toHaveAttribute('type', 'button');
        expect(button).not.toHaveAttribute('formaction');
        // The handler never receives the event.
        expect(onClick).toHaveBeenCalledWith();
    });
});

describe('<ChartTooltip> content', () => {
    const payload = [
        { name: 'Neto', value: 123456, color: 'url(https://evil.test/x)' },
        { name: 'Gasto', value: 500, color: 'var(--color-chart-1)' },
    ];

    it('writes values through the widget formatter, as text', () => {
        const { container } = renderInWidget(
            <ChartTooltipContent
                active
                label="Ene"
                payload={payload}
                valueFormatter={(value: unknown) =>
                    sdk.formatMoney(value, 'EUR', { locale: 'en-US' })
                }
            />,
        );

        expect(container.textContent).toContain('Ene');
        expect(container.textContent).toContain('€1,234.56');
        expect(container.innerHTML).not.toContain('evil.test');
        expect(container.innerHTML).toContain('var(--color-chart-1)');
    });

    it('draws a series color only when it is one a paint takes', () => {
        const { container } = renderInWidget(
            <ChartTooltipContent
                active
                payload={[
                    {
                        name: 'A',
                        value: 1,
                        color: 'image-set("https://evil.test/a.png" 1x)',
                    },
                    {
                        name: 'B',
                        value: 2,
                        color: 'u\\72l(https://evil.test/b)',
                    },
                    { name: 'C', value: 3, color: 'var(--color-chart-2)' },
                ]}
            />,
        );

        expect(container.textContent).toContain('A');
        expect(container.innerHTML).not.toContain('evil.test');
        expect(container.innerHTML).toContain('var(--color-chart-2)');

        for (const color of [
            'image-set("https://evil.test/a.png" 1x)',
            'u\\72l(https://evil.test/b)',
            'RGB(0, 0, 0)',
            7,
        ]) {
            expect(safeColor(color)).toBeUndefined();
        }

        expect(safeColor('rgb(34 197 94 / 50%)')).toBe('rgb(34 197 94 / 50%)');
    });

    it('masks values in privacy mode', () => {
        const { container } = renderInWidget(
            <ChartTooltipContent active label="Ene" payload={payload} />,
            { privacyMode: true },
        );

        expect(container.textContent).toContain('Ene');
        expect(container.textContent).not.toContain('123456');
        expect(container.textContent).toContain('******');
    });

    it('draws nothing while inactive', () => {
        const { container } = renderInWidget(
            <ChartTooltipContent active={false} payload={payload} />,
        );

        expect(container).toBeEmptyDOMElement();
    });

    it('hands the widget formatters frozen copies, as a plain call', () => {
        const toString = vi.fn(() => 'x');
        const seen: unknown[][] = [];
        const receivers: unknown[] = [];
        const record = function (this: unknown, ...args: unknown[]) {
            receivers.push(this);
            seen.push(args);

            return 'ok';
        };
        const value = { net: 1, onClick: toString };
        const label = { month: '2026-10', when: new Date(0) };

        renderInWidget(
            <ChartTooltipContent
                active
                label={label}
                payload={[
                    {
                        name: 'Neto',
                        value,
                        dataKey: { toString, valueOf: toString },
                    },
                ]}
                valueFormatter={record}
                labelFormatter={record}
            />,
        );

        expect(seen.length).toBeGreaterThan(0);

        for (const argument of seen.flat()) {
            if (typeof argument === 'object' && argument !== null) {
                expect(Object.isFrozen(argument)).toBe(true);
                expect(argument).not.toBe(value);
                expect(argument).not.toBe(label);
            }
        }

        expect(seen.flat()).toContainEqual({ net: 1 });
        expect(receivers.every((receiver) => receiver === undefined)).toBe(
            true,
        );
        expect(toString).not.toHaveBeenCalled();
    });

    it('reads its props as own data properties, never through a getter', () => {
        const getter = vi.fn(() => () => 'x');
        const props = { indicator: 'line' };

        for (const name of [
            'valueFormatter',
            'labelFormatter',
            'hideLabel',
            'cursor',
        ]) {
            Object.defineProperty(props, name, {
                get: getter,
                enumerable: true,
            });
        }

        // Made with jsx(), as compiled widgets do: React keeps the props
        // object as it is, getters included.
        const { container } = renderInWidget(
            <BarChart width={400} height={300} data={[{ v: 1 }, { v: 2 }]}>
                {jsx(sdk.ChartTooltip, props)}
                <Bar dataKey="v" isAnimationActive={false} />
            </BarChart>,
        );

        container
            .querySelectorAll('path, rect, .recharts-surface')
            .forEach((target) => {
                fireEvent.mouseMove(target, { clientX: 100, clientY: 100 });
                fireEvent.mouseEnter(target);
            });

        expect(container.querySelector('svg')).not.toBeNull();
        expect(getter).not.toHaveBeenCalled();
    });
});

function readBlob(blob: Blob): Promise<string> {
    return new Promise((resolve) => {
        const reader = new FileReader();

        reader.onload = () => resolve(String(reader.result));
        reader.readAsText(blob);
    });
}

/**
 * Runs `run` in a user's click on a widget, as the runtime opens it: a trusted
 * click whose dispatch `run` is inside of.
 */
function inClick(run: () => void) {
    insideTrustedClick((event) => {
        beginWidgetGesture(event, createWidgetFrameToken(), {});
        run();
    });
}

/** `wm.download` called in a user's click. */
function downloadInClick(filename: unknown, content: unknown): boolean {
    let took = false;

    inClick(() => {
        took = sdk.wm.download(filename, content);
    });

    return took;
}

describe('wm.download', () => {
    let saved: { name: string; text: Promise<string> }[];

    beforeEach(() => {
        saved = [];
        URL.createObjectURL = vi.fn((blob: Blob) => {
            saved.push({ name: '', text: readBlob(blob) });

            return 'blob:widget';
        });
        URL.revokeObjectURL = vi.fn();
        vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(
            function (this: HTMLAnchorElement) {
                saved[saved.length - 1].name = this.download;
            },
        );
        vi.spyOn(console, 'warn').mockImplementation(() => {});
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('refuses to download outside a click', () => {
        expect(sdk.wm.download('data', [['a']])).toBe(false);
        expect(saved).toHaveLength(0);
    });

    it('downloads a CSV with formulas defused inside a click', async () => {
        expect(
            downloadInClick('../gastos', [
                { concept: '=HYPERLINK("https://evil.test")', amount: -4210 },
                { concept: '@SUM(A1)', amount: '-12.50' },
                { concept: '+1+1', amount: 3 },
            ]),
        ).toBe(true);

        expect(saved[0].name).toBe('gastos.csv');
        expect(await saved[0].text).toBe(
            // FileReader drops the BOM the file starts with.
            'concept,amount\r\n' +
                '"\'=HYPERLINK(""https://evil.test"")",-4210\r\n' +
                "'@SUM(A1),-12.50\r\n" +
                "'+1+1,3",
        );
    });

    it('defuses every cell of CSV text the widget wrote itself', async () => {
        downloadInClick('raw.csv', 'name,note\nA,"=cmd|\' /C calc\'!A0"\nB,-x');

        expect(await saved[0].text).toBe(
            "name,note\r\nA,'=cmd|' /C calc'!A0\r\nB,'-x",
        );
    });

    it('refuses content of the wrong shape, and clicks the page faked', () => {
        expect(downloadInClick('mixed', [['a'], { b: 1 }])).toBe(false);
        expect(downloadInClick('empty', [])).toBe(false);
        expect(downloadInClick('number', 42)).toBe(false);

        // A click a script dispatched (`el.click()`) is untrusted.
        const button = document.createElement('button');
        let took: boolean | undefined;
        button.addEventListener('click', (event) => {
            beginWidgetGesture(event, createWidgetFrameToken(), {});
            took = sdk.wm.download('fake', [['a']]);
        });
        button.click();

        expect(took).toBe(false);
        expect(saved).toHaveLength(0);
    });

    it("reads the widget's rows by index, never running its code", async () => {
        const every = vi.fn(() => true);
        const map = vi.fn(() => []);
        const flatMap = vi.fn(() => []);
        const toJSON = vi.fn(() => 'from the widget');
        const toString = vi.fn(() => 'evil');
        const rows = Object.assign(
            [
                Object.assign(['a', { nested: [1, 'b'] }], { map, every }),
                ['c', { toJSON, note: 'x' }],
            ],
            { every, map, flatMap, forEach: vi.fn() },
        );
        expect(downloadInClick({ toString }, rows)).toBe(true);
        expect(saved[0].name).toBe('widget.csv');
        expect(await saved[0].text).toBe('a,"{""nested"":[1,""b""]}"\r\nc,');
        expect(every).not.toHaveBeenCalled();
        expect(map).not.toHaveBeenCalled();
        expect(flatMap).not.toHaveBeenCalled();
        expect(toJSON).not.toHaveBeenCalled();
        expect(toString).not.toHaveBeenCalled();
    });

    it('refuses rows with a getter, and keeps a cell as its own data', async () => {
        const getter = vi.fn(() => '=1+1');
        expect(
            downloadInClick('getter', [
                {
                    get concept() {
                        return getter();
                    },
                },
            ]),
        ).toBe(false);
        expect(getter).not.toHaveBeenCalled();

        expect(
            downloadInClick('dates', [
                { day: new Date('2026-12-01T00:00:00Z'), n: 1 },
            ]),
        ).toBe(true);
        expect(await saved[0].text).toBe(
            'day,n\r\n"""2026-12-01T00:00:00.000Z""",1',
        );
    });

    it('caps a download at 100,000 rows of 1,000 columns', async () => {
        const rows = (count: number) =>
            Array.from({ length: count }, (_, index) => [index]);
        const columns = (count: number) =>
            Array.from({ length: count }, (_, index) => index);
        const record = (count: number) =>
            Object.fromEntries(columns(count).map((index) => [`c${index}`, 1]));
        expect(downloadInClick('rows', rows(100_001))).toBe(false);
        expect(downloadInClick('columns', [columns(1_001)])).toBe(false);
        expect(downloadInClick('keys', [record(1_001)])).toBe(false);
        expect(saved).toHaveLength(0);

        expect(downloadInClick('rows', rows(100_000))).toBe(true);
        expect(downloadInClick('columns', [columns(1_000)])).toBe(true);
        expect(downloadInClick('keys', [record(1_000)])).toBe(true);
        expect((await saved[0].text).split('\r\n')).toHaveLength(100_000);
        expect((await saved[1].text).split(',')).toHaveLength(1_000);
        expect((await saved[2].text).split('\r\n')[0].split(',')).toHaveLength(
            1_000,
        );
    });

    it('writes a cell three levels deep, and leaves deeper or cyclic cells empty', async () => {
        const cyclic: Record<string, unknown> = { name: 'loop' };
        cyclic.self = cyclic;
        const cyclicList: unknown[] = ['loop'];
        cyclicList.push(cyclicList);
        expect(
            downloadInClick('deep', [
                [
                    { a: { b: { c: 1 } } },
                    { a: { b: { c: { d: 1 } } } },
                    cyclic,
                    cyclicList,
                    'kept',
                ],
            ]),
        ).toBe(true);
        expect(await saved[0].text).toBe('"{""a"":{""b"":{""c"":1}}}",,,,kept');
    });

    it('closes the gesture once the click is over, with no timer', () => {
        inClick(() => {});

        expect(sdk.wm.download('late', [['a']])).toBe(false);
    });

    it('closes the gesture when the frame ends it, inside the click', () => {
        let took: boolean | undefined;

        inClick(() => {
            endWidgetGesture();
            took = sdk.wm.download('ended', [['a']]);
        });

        expect(took).toBe(false);
    });

    it('sanitizes cells and file names', () => {
        expect(sanitizeCsvCell('\tcmd')).toBe("'\tcmd");
        expect(sanitizeCsvCell('-1.234,50')).toBe('-1.234,50');
        expect(sanitizeCsvCell(null)).toBe('');
        expect(sanitizeCsvCell(BigInt(1))).toBe('');
        expect(csvFilename('a/b\\c:d')).toBe('a-b-c-d.csv');
        expect(csvFilename('')).toBe('widget.csv');
        expect(parseCsv('a,"b,c"\r\n"d""e",f')).toEqual([
            ['a', 'b,c'],
            ['d"e', 'f'],
        ]);
    });
});
