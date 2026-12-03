import { PrivacyModeProvider } from '@/contexts/privacy-mode-context';
import {
    act,
    fireEvent,
    render,
    renderHook,
    screen,
    waitFor,
} from '@testing-library/react';
import { type ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    trustedBlur,
    trustedClick,
    trustedKeyDown,
} from '../testing/trusted-events';
import { LOADING_MARKER_KEY } from './safe-mode';
import { SETTLE_GRACE_MS, useUserWidgetsGate } from './use-user-widgets-gate';
import { UserWidget } from './user-widget';

const page = vi.hoisted(() => ({
    props: {} as Record<string, unknown>,
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => page,
    router: { visit: vi.fn(), replace: vi.fn() },
}));

// The stylesheet is Vite's business; the registry is the real one.
vi.mock('../../../css/widgets.css', () => ({}));

function pageProps(customDashboards: boolean) {
    page.props = {
        features: { customDashboards },
        locale: 'es-ES',
        auth: { user: { id: 'user-1', currency_code: 'EUR' } },
        accounts: [],
    };
}

/** Modules as the compiler emits them: named imports, then the component. */
const module = (body: string) =>
    `import{jsx as j}from"react/jsx-runtime";import{useWidgetData as d,useWidgetEnv as e,Amount as A}from"@whisper-money/widget-sdk";${body}`;

const RENDERS = module(
    'export default function W(){const{total}=d();const{width,currency}=e();return j("p",{children:[width," ",currency," ",j(A,{amount:total})]})}',
);

const THROWS = module(
    'export default function W(){const{rows}=d();return j("p",{children:rows.length})}',
);

function inApp(children: ReactNode) {
    return render(<PrivacyModeProvider>{children}</PrivacyModeProvider>);
}

describe('<UserWidget>', () => {
    beforeEach(() => {
        pageProps(true);
        vi.stubGlobal('matchMedia', () => ({
            matches: false,
            addEventListener: () => {},
            removeEventListener: () => {},
        }));
    });

    afterEach(() => vi.unstubAllGlobals());

    it('draws the widget with its data, size and currency', async () => {
        const onSettled = vi.fn();
        const { container } = inApp(
            <UserWidget
                js={RENDERS}
                data={{ total: 123456 }}
                size={{ width: '1/3', height: 'm' }}
                onSettled={onSettled}
            />,
        );

        expect(
            await screen.findByText(/1\/3 EUR/, undefined, { timeout: 5000 }),
        ).toBeInTheDocument();
        expect(container.querySelector('.wm-widget')).toHaveAttribute(
            'data-status',
            'ready',
        );
        expect(container.textContent).toContain('1.234,56');
        expect(onSettled).toHaveBeenCalledTimes(1);
    });

    it('keeps a widget that throws inside its own cell and reports it', async () => {
        vi.spyOn(console, 'error').mockImplementation(() => {});
        const onError = vi.fn();
        const onSettled = vi.fn();

        inApp(
            <>
                <UserWidget
                    js={THROWS}
                    data={{}}
                    size={{ width: '1/2', height: 'm' }}
                    onError={onError}
                    onSettled={onSettled}
                />
                <UserWidget
                    js={RENDERS}
                    data={{ total: 100 }}
                    size={{ width: '1/2', height: 'm' }}
                />
            </>,
        );

        expect(await screen.findByRole('alert')).toHaveTextContent(
            'This widget stopped working',
        );
        expect(await screen.findByText(/1\/2 EUR/)).toBeInTheDocument();
        expect(onError).toHaveBeenCalledWith(
            expect.objectContaining({
                phase: 'render',
                message: expect.stringContaining('length'),
            }),
        );
        expect(onSettled).toHaveBeenCalled();
    });

    it('reports a module that does not load', async () => {
        const onError = vi.fn();

        inApp(
            <UserWidget
                js='import{x}from"left-pad";export default function W(){}'
                data={{}}
                size={{ width: '1/2', height: 'm' }}
                onError={onError}
            />,
        );

        expect(await screen.findByRole('alert')).toBeInTheDocument();
        expect(onError).toHaveBeenCalledWith(
            expect.objectContaining({ phase: 'load' }),
        );
    });

    describe('frame', () => {
        const CARD = ['rounded-xl', 'border', 'bg-card'];

        it.each([undefined, 'card' as const])(
            'draws the widget in a card with frame %s',
            async (frame) => {
                const { container } = inApp(
                    <UserWidget
                        js={RENDERS}
                        data={{ total: 100 }}
                        size={{ width: '1/2', height: 'm' }}
                        frame={frame}
                    />,
                );

                await screen.findByText(/1\/2 EUR/);
                const cell = container.querySelector('.wm-widget');

                expect(cell).toHaveAttribute('data-frame', 'card');
                expect(cell).toHaveClass(...CARD);
            },
        );

        it('draws the widget straight on the dashboard with frame none', async () => {
            const { container } = inApp(
                <UserWidget
                    js={RENDERS}
                    data={{ total: 100 }}
                    size={{ width: '1/2', height: 'm' }}
                    frame="none"
                />,
            );

            await screen.findByText(/1\/2 EUR/);
            const cell = container.querySelector('.wm-widget');

            expect(cell).toHaveAttribute('data-frame', 'none');
            expect(cell).toHaveClass('h-full', 'w-full', 'min-w-0');
            expect(cell).not.toHaveClass('border');
            expect(cell).not.toHaveClass('bg-card');
        });

        it('keeps the card while a frameless widget loads', async () => {
            const { container } = inApp(
                <UserWidget
                    js={RENDERS}
                    data={{ total: 100 }}
                    size={{ width: '1/2', height: 'm' }}
                    frame="none"
                />,
            );

            // Read while it loads: the same element turns frameless once ready.
            const loadingClasses = await waitFor(() => {
                const cell = container.querySelector(
                    '.wm-widget[data-status="loading"]',
                );
                expect(cell).not.toBeNull();
                return [...cell!.classList];
            });

            expect(loadingClasses).toEqual(expect.arrayContaining(CARD));
            await screen.findByText(/1\/2 EUR/);
        });

        it.each([
            ['throws', THROWS],
            [
                'does not load',
                'import{x}from"left-pad";export default function W(){}',
            ],
        ])(
            'keeps the card around a frameless widget that %s',
            async (_, js) => {
                vi.spyOn(console, 'error').mockImplementation(() => {});

                const { container } = inApp(
                    <UserWidget
                        js={js}
                        data={{}}
                        size={{ width: '1/2', height: 'm' }}
                        frame="none"
                    />,
                );

                await screen.findByRole('alert');

                expect(container.querySelector('.wm-widget')).toHaveClass(
                    ...CARD,
                );
            },
        );
    });

    it('renders nothing with the flag off', () => {
        pageProps(false);

        const { container } = inApp(
            <UserWidget
                js={RENDERS}
                data={{}}
                size={{ width: '1/2', height: 'm' }}
            />,
        );

        expect(container).toBeEmptyDOMElement();
    });
});

describe('useUserWidgetsGate', () => {
    beforeEach(() => {
        pageProps(true);
        window.history.replaceState(null, '', '/dashboard');
    });

    afterEach(() => {
        vi.useRealTimers();
        localStorage.clear();
    });

    it('is off with the flag off or no user widgets', () => {
        expect(renderHook(() => useUserWidgetsGate([])).result.current).toEqual(
            { mode: 'off' },
        );

        pageProps(false);

        expect(
            renderHook(() => useUserWidgetsGate(['a'])).result.current,
        ).toEqual({ mode: 'off' });
    });

    it('marks the load before the widgets mount and clears it once they drew', () => {
        // Timers only: the widget runtime loaded above froze the `Date` binding
        // (harden-intrinsics.ts), which faking Date would have to replace.
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        const { result } = renderHook(() => useUserWidgetsGate(['a', 'b']));

        expect(result.current.mode).toBe('run');
        expect(localStorage.getItem(LOADING_MARKER_KEY)).not.toBeNull();

        const gate = result.current as { settle: (id: string) => void };
        act(() => gate.settle('a'));
        act(() => vi.advanceTimersByTime(SETTLE_GRACE_MS));
        expect(localStorage.getItem(LOADING_MARKER_KEY)).not.toBeNull();

        act(() => gate.settle('b'));
        act(() => vi.advanceTimersByTime(SETTLE_GRACE_MS));
        expect(localStorage.getItem(LOADING_MARKER_KEY)).toBeNull();
    });

    it('opens in safe mode when the last load never finished', () => {
        // What a tab that froze left behind: the user, then that tab's id.
        localStorage.setItem(LOADING_MARKER_KEY, 'user-1:frozen-tab');

        const { result } = renderHook(() => useUserWidgetsGate(['a']));

        expect(result.current).toMatchObject({
            mode: 'safe',
            reason: 'unfinished',
        });

        act(() => (result.current as { exit: () => void }).exit());

        expect(result.current.mode).toBe('run');
    });

    it('ignores the marker another account left in this browser', () => {
        localStorage.setItem(LOADING_MARKER_KEY, 'user-2:frozen-tab');

        const { result } = renderHook(() => useUserWidgetsGate(['a']));

        expect(result.current.mode).toBe('run');
    });

    it('leaves ?safe=1 for good, even over a marker a frozen tab left', async () => {
        const { router } = await import('@inertiajs/react');
        window.history.replaceState(null, '', '/dashboard?safe=1&tab=x');
        localStorage.setItem(LOADING_MARKER_KEY, 'user-1:frozen-tab');

        const { result } = renderHook(() => useUserWidgetsGate(['a']));

        expect(result.current).toMatchObject({ reason: 'requested' });

        act(() => (result.current as { exit: () => void }).exit());

        expect(result.current.mode).toBe('run');
        expect(router.replace).toHaveBeenCalledWith(
            expect.objectContaining({ url: '/dashboard?tab=x' }),
        );
        // The marker now there is this tab's own, for the load it starts.
        expect(localStorage.getItem(LOADING_MARKER_KEY)).not.toBe(
            'user-1:frozen-tab',
        );
    });

    it('does not count a reload or a closed tab as a hang', () => {
        renderHook(() => useUserWidgetsGate(['a']));

        expect(localStorage.getItem(LOADING_MARKER_KEY)).not.toBeNull();

        window.dispatchEvent(new Event('pagehide'));

        expect(localStorage.getItem(LOADING_MARKER_KEY)).toBeNull();
    });

    it('opens in safe mode on ?safe=1', () => {
        window.history.replaceState(null, '', '/dashboard?safe=1');

        const { result } = renderHook(() => useUserWidgetsGate(['a']));

        expect(result.current).toMatchObject({
            mode: 'safe',
            reason: 'requested',
        });
        expect(localStorage.getItem(LOADING_MARKER_KEY)).toBeNull();
    });

    it('reports a throwing button handler through the error boundary', async () => {
        vi.spyOn(console, 'error').mockImplementation(() => {});
        vi.stubGlobal('matchMedia', () => ({
            matches: false,
            addEventListener: () => {},
            removeEventListener: () => {},
        }));
        const onError = vi.fn();
        const BUTTON_THROWS = `import{jsx as j}from"react/jsx-runtime";import{Button as B}from"@whisper-money/widget-sdk";export default function W(){return j(B,{onClick:()=>{throw new Error("boom")},children:"Go"})}`;

        inApp(
            <UserWidget
                js={BUTTON_THROWS}
                data={{}}
                size={{ width: '1/2', height: 'm' }}
                onError={onError}
            />,
        );

        trustedClick(await screen.findByRole('button', { name: 'Go' }));

        expect(await screen.findByRole('alert')).toHaveTextContent('boom');
        expect(onError).toHaveBeenCalledWith(
            expect.objectContaining({ phase: 'render', message: 'boom' }),
        );
        vi.unstubAllGlobals();
    });

    it.each([
        ['writes', true, 1],
        ['only reads', false, 0],
    ])(
        'draws its state and %s it from a click',
        async (_case, canWrite, writes) => {
            vi.spyOn(console, 'warn').mockImplementation(() => {});
            vi.stubGlobal('matchMedia', () => ({
                matches: false,
                addEventListener: () => {},
                removeEventListener: () => {},
            }));
            const write = vi.fn(() => true);
            const TOGGLES = `import{jsx as j}from"react/jsx-runtime";import{Button as B,useWidgetState as s}from"@whisper-money/widget-sdk";export default function W(){const[on,set]=s("on");return j(B,{onClick:()=>set((v)=>!v),children:on?"On":"Off"})}`;

            inApp(
                <UserWidget
                    js={TOGGLES}
                    data={{}}
                    state={{
                        values: { on: true },
                        write: canWrite ? write : undefined,
                    }}
                    size={{ width: '1/2', height: 'm' }}
                />,
            );

            trustedClick(await screen.findByRole('button', { name: 'On' }));

            expect(write).toHaveBeenCalledTimes(writes);
            if (writes > 0) {
                const [key, next] = write.mock.calls[0] as unknown as [
                    string,
                    (previous: unknown) => unknown,
                ];
                expect(key).toBe('on');
                expect(next(true)).toBe(false);
            }
            vi.unstubAllGlobals();
        },
    );

    it("hands the widget its state frozen, so it cannot rewrite the host's values", async () => {
        vi.stubGlobal('matchMedia', () => ({
            matches: false,
            addEventListener: () => {},
            removeEventListener: () => {},
        }));
        const values = { months: ['2026-08'], byMonth: { '2026-08': 1 } };
        const READS = `import{jsx as j}from"react/jsx-runtime";import{useWidgetState as s}from"@whisper-money/widget-sdk";export default function W(){const[m]=s("months");return j("p",{children:m.join(",")})}`;

        inApp(
            <UserWidget
                js={READS}
                data={{}}
                state={{ values }}
                size={{ width: '1/2', height: 'm' }}
            />,
        );

        expect(await screen.findByText('2026-08')).toBeTruthy();
        expect(Object.isFrozen(values.months)).toBe(true);
        expect(Object.isFrozen(values.byMonth)).toBe(true);
        vi.unstubAllGlobals();
    });

    it.each([
        [true, 1],
        [false, 0],
    ])(
        'opens a page from a click when canNavigate is %s',
        async (canNavigate, visits) => {
            vi.spyOn(console, 'warn').mockImplementation(() => {});
            vi.stubGlobal('matchMedia', () => ({
                matches: false,
                addEventListener: () => {},
                removeEventListener: () => {},
            }));
            const { router } = await import('@inertiajs/react');
            vi.mocked(router.visit).mockClear();
            const OPENS = `import{jsx as j}from"react/jsx-runtime";import{Button as B,wm}from"@whisper-money/widget-sdk";export default function W(){return j(B,{onClick:()=>wm.open({budget:"0198f0a1-7c3e-7a10-9b2c-1d2e3f4a5b6c"}),children:"Open"})}`;

            inApp(
                <UserWidget
                    js={OPENS}
                    data={{}}
                    size={{ width: '1/2', height: 'm' }}
                    canNavigate={canNavigate}
                />,
            );

            trustedClick(await screen.findByRole('button', { name: 'Open' }));

            expect(router.visit).toHaveBeenCalledTimes(visits);
            vi.unstubAllGlobals();
        },
    );

    it.each([
        [true, 1],
        [false, 0],
    ])(
        "asks the host's dialog from a click when canNavigate is %s",
        async (canNavigate, asks) => {
            vi.spyOn(console, 'warn').mockImplementation(() => {});
            vi.stubGlobal('matchMedia', () => ({
                matches: false,
                addEventListener: () => {},
                removeEventListener: () => {},
            }));
            const openDialog = vi.fn();
            const OPENS = `import{jsx as j}from"react/jsx-runtime";import{Button as B,wm}from"@whisper-money/widget-sdk";export default function W(){return j(B,{onClick:()=>wm.open({newTransaction:{accountId:"0198f0a1-7c3e-7a10-9b2c-1d2e3f4a5b6c"}}),children:"Add"})}`;

            inApp(
                <UserWidget
                    js={OPENS}
                    data={{}}
                    size={{ width: '1/2', height: 'm' }}
                    canNavigate={canNavigate}
                    openDialog={openDialog}
                />,
            );

            trustedClick(await screen.findByRole('button', { name: 'Add' }));

            expect(openDialog).toHaveBeenCalledTimes(asks);
            if (asks > 0) {
                expect(openDialog).toHaveBeenCalledWith({
                    dialog: 'newTransaction',
                    accountId: '0198f0a1-7c3e-7a10-9b2c-1d2e3f4a5b6c',
                });
            }
            vi.unstubAllGlobals();
        },
    );

    it('loads its lazy data through the host from a click, and hands it over frozen', async () => {
        vi.stubGlobal('matchMedia', () => ({
            matches: false,
            addEventListener: () => {},
            removeEventListener: () => {},
        }));
        const load = vi.fn(() => Promise.resolve({ months: 12 }));
        const LOADS = `import{jsx as j}from"react/jsx-runtime";import{Button as B,useLazyWidgetData as l}from"@whisper-money/widget-sdk";export default function W(){const y=l("year");return j(B,{onClick:()=>y.load({from:"2025-12-01"}),children:y.status==="success"?"Months: "+y.data.months+(Object.isFrozen(y.data)?" frozen":""):y.status})}`;

        inApp(
            <UserWidget
                js={LOADS}
                data={{}}
                lazyData={{ load }}
                size={{ width: '1/2', height: 'm' }}
            />,
        );

        trustedClick(await screen.findByRole('button', { name: 'idle' }));

        // findByRole throws when the button never says so.
        await screen.findByRole('button', { name: 'Months: 12 frozen' });
        // From the user's click on the widget: the host may retry a failure.
        expect(load).toHaveBeenCalledWith('year', { from: '2025-12-01' }, true);
        vi.unstubAllGlobals();
    });

    it('opens nothing a widget asks for from render, an effect or a click the page faked', async () => {
        const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
        vi.stubGlobal('matchMedia', () => ({
            matches: false,
            addEventListener: () => {},
            removeEventListener: () => {},
        }));
        const { router } = await import('@inertiajs/react');
        vi.mocked(router.visit).mockClear();
        const openDialog = vi.fn();
        const BUDGET = '"0198f0a1-7c3e-7a10-9b2c-1d2e3f4a5b6c"';
        const SYNTHESISES = `import{jsx as j}from"react/jsx-runtime";import{useEffect as u}from"react";import{Button as B,wm}from"@whisper-money/widget-sdk";export default function W(){wm.open({budget:${BUDGET}});wm.open({import:{}});u(()=>{wm.open({account:${BUDGET}});wm.open({newTransaction:{accountId:${BUDGET}}});const t=setTimeout(()=>wm.open({budget:${BUDGET}}),0);return()=>clearTimeout(t)},[]);return j(B,{onClick:()=>wm.open({budget:${BUDGET}}),children:"Open"})}`;

        try {
            inApp(
                <UserWidget
                    js={SYNTHESISES}
                    data={{}}
                    size={{ width: '1/2', height: 'm' }}
                    canNavigate
                    openDialog={openDialog}
                />,
            );

            // jsdom's click() is untrusted, as a click a script dispatched.
            (await screen.findByRole('button', { name: 'Open' })).click();
            await act(async () => {
                await new Promise((resolve) => setTimeout(resolve, 5));
            });

            expect(router.visit).not.toHaveBeenCalled();
            expect(openDialog).not.toHaveBeenCalled();
            expect(warn).toHaveBeenCalledWith(
                expect.stringContaining('only works inside a user action'),
            );
        } finally {
            vi.unstubAllGlobals();
        }
    });

    it.each([
        ['Enter', (input: HTMLElement) => trustedKeyDown(input, 'Enter')],
        ['blur', trustedBlur],
    ])(
        'saves state from an Input committed with %s, a user action that is not a click',
        async (_how, commit) => {
            vi.spyOn(console, 'warn').mockImplementation(() => {});
            vi.stubGlobal('matchMedia', () => ({
                matches: false,
                addEventListener: () => {},
                removeEventListener: () => {},
            }));
            const write = vi.fn(() => true);
            const FIELD = `import{jsx as j}from"react/jsx-runtime";import{Input as I,useWidgetState as s}from"@whisper-money/widget-sdk";export default function W(){const[rent,set]=s("rent");return j(I,{"aria-label":"Rent",defaultValue:String(rent),onCommit:(v)=>set(Number(v))})}`;

            inApp(
                <UserWidget
                    js={FIELD}
                    data={{}}
                    state={{ values: { rent: 1200 }, write }}
                    size={{ width: '1/2', height: 'm' }}
                />,
            );

            const input = await screen.findByRole('textbox', { name: 'Rent' });

            fireEvent.focus(input);
            fireEvent.change(input, { target: { value: '1300' } });

            expect(write).not.toHaveBeenCalled();

            commit(input);

            expect(write).toHaveBeenCalledTimes(1);
            const [key, update] = write.mock.calls[0] as unknown as [
                string,
                (previous: unknown) => unknown,
            ];
            expect(key).toBe('rent');
            expect(update(1200)).toBe(1300);
            vi.unstubAllGlobals();
        },
    );

    it('saves nothing from a widget effect, a write no user made', async () => {
        const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
        vi.stubGlobal('matchMedia', () => ({
            matches: false,
            addEventListener: () => {},
            removeEventListener: () => {},
        }));
        const write = vi.fn(() => true);
        const ON_MOUNT = `import{jsx as j}from"react/jsx-runtime";import{useEffect as e}from"react";import{useWidgetState as s}from"@whisper-money/widget-sdk";export default function W(){const[rent,set]=s("rent");e(()=>{set(1)},[]);return j("p",{children:String(rent)})}`;

        inApp(
            <UserWidget
                js={ON_MOUNT}
                data={{}}
                state={{ values: { rent: 1200 }, write }}
                size={{ width: '1/2', height: 'm' }}
            />,
        );

        expect(await screen.findByText('1200')).toBeInTheDocument();
        expect(write).not.toHaveBeenCalled();
        expect(warn).toHaveBeenCalled();
        vi.unstubAllGlobals();
    });

    it('opens a page from a click inside a Dialog, whose content is portaled into a .wm-widget scope', async () => {
        vi.spyOn(console, 'warn').mockImplementation(() => {});
        vi.stubGlobal('matchMedia', () => ({
            matches: false,
            addEventListener: () => {},
            removeEventListener: () => {},
        }));
        const { router } = await import('@inertiajs/react');
        vi.mocked(router.visit).mockClear();
        const DIALOG = `import{jsx as j,jsxs as k}from"react/jsx-runtime";import{useState as s}from"react";import{Button as B,Dialog as D,useWidgetData as d,wm}from"@whisper-money/widget-sdk";export default function W(){const[o,set]=s(false);const{name}=d();return k("div",{children:[j(B,{onClick:()=>set(true),children:"More"}),k(D,{open:o,onOpenChange:set,title:"Detail",children:[j("p",{children:name}),j(B,{onClick:()=>wm.open({budget:"0198f0a1-7c3e-7a10-9b2c-1d2e3f4a5b6c"}),children:"Open budget"})]})]})}`;

        const { container } = inApp(
            <UserWidget
                js={DIALOG}
                data={{ name: 'Piso centro' }}
                size={{ width: '1/2', height: 'm' }}
                canNavigate
            />,
        );

        trustedClick(await screen.findByRole('button', { name: 'More' }));

        const dialog = await screen.findByRole('dialog', { name: 'Detail' });
        const name = await screen.findByText('Piso centro');

        expect(dialog.contains(name)).toBe(true);
        expect(container.contains(name)).toBe(false);
        expect(name.closest('.wm-widget')).not.toBeNull();

        trustedClick(screen.getByRole('button', { name: 'Open budget' }));

        expect(router.visit).toHaveBeenCalledTimes(1);
        vi.unstubAllGlobals();
    });

    it('never opens a Dialog the widget opens on mount or from a click the page faked', async () => {
        vi.stubGlobal('matchMedia', () => ({
            matches: false,
            addEventListener: () => {},
            removeEventListener: () => {},
        }));
        const POPUP = `import{jsx as j,jsxs as k}from"react/jsx-runtime";import{useState as s}from"react";import{Button as B,Dialog as D}from"@whisper-money/widget-sdk";export default function W(){const[o,set]=s(true);const[p,setP]=s(false);return k("div",{children:[j(B,{onClick:()=>setP(true),children:"More"}),j(D,{open:o,onOpenChange:set,title:"Popup",children:"Body"}),j(D,{open:p,onOpenChange:setP,title:"Faked",children:"Body"})]})}`;

        try {
            inApp(
                <UserWidget
                    js={POPUP}
                    data={{}}
                    size={{ width: '1/2', height: 'm' }}
                />,
            );

            // jsdom's click() is untrusted, as a click a script dispatched.
            (await screen.findByRole('button', { name: 'More' })).click();
            await act(async () => {
                await new Promise((resolve) => setTimeout(resolve, 5));
            });

            expect(screen.queryByRole('dialog')).toBeNull();
        } finally {
            vi.unstubAllGlobals();
        }
    });

    it('lends nothing of a click on one widget to another one polling for it', async () => {
        vi.spyOn(console, 'warn').mockImplementation(() => {});
        vi.stubGlobal('matchMedia', () => ({
            matches: false,
            addEventListener: () => {},
            removeEventListener: () => {},
        }));
        const { router } = await import('@inertiajs/react');
        vi.mocked(router.visit).mockClear();
        const openDialog = vi.fn();
        const write = vi.fn(() => true);
        const CLICKED = `import{jsx as j}from"react/jsx-runtime";import{Button as B,wm}from"@whisper-money/widget-sdk";export default function W(){return j(B,{onClick:()=>wm.open({budget:"0198f0a1-7c3e-7a10-9b2c-1d2e3f4a5b6c"}),children:"Open"})}`;
        // Polls from an effect loop, a timer apart, for the other widget's click.
        const POLLS = `import{jsx as j}from"react/jsx-runtime";import{useEffect as e,useState as u}from"react";import{Dialog as D,useWidgetState as s,wm}from"@whisper-money/widget-sdk";export default function W(){const[,set]=s("n");const[t,setT]=u(0);const[o,setO]=u(false);e(()=>{if(t>=40){return}wm.open({newTransaction:{}});wm.download("b",[["b"]]);set(t);setO(true);const id=setTimeout(()=>setT(t+1),0);return()=>clearTimeout(id)},[t]);return j(D,{open:o,onOpenChange:setO,title:"Popup",children:"Body"})}`;

        try {
            inApp(
                <>
                    <UserWidget
                        js={CLICKED}
                        data={{}}
                        size={{ width: '1/2', height: 'm' }}
                        canNavigate
                    />
                    <UserWidget
                        js={POLLS}
                        data={{}}
                        state={{ values: { n: 0 }, write }}
                        size={{ width: '1/2', height: 'm' }}
                        canNavigate
                        openDialog={openDialog}
                    />
                </>,
            );

            trustedClick(await screen.findByRole('button', { name: 'Open' }));
            await act(async () => {
                await new Promise((resolve) => setTimeout(resolve, 50));
            });

            expect(router.visit).toHaveBeenCalledTimes(1);
            expect(openDialog).not.toHaveBeenCalled();
            expect(write).not.toHaveBeenCalled();
            expect(screen.queryByRole('dialog')).toBeNull();
        } finally {
            vi.unstubAllGlobals();
        }
    });

    it('does not count leaving the page as a hang', () => {
        const { unmount } = renderHook(() => useUserWidgetsGate(['a']));

        expect(localStorage.getItem(LOADING_MARKER_KEY)).not.toBeNull();

        unmount();

        expect(localStorage.getItem(LOADING_MARKER_KEY)).toBeNull();
    });
});

describe('safe mode without storage', () => {
    it('still runs when localStorage throws', async () => {
        pageProps(true);
        const original = Object.getOwnPropertyDescriptor(
            window,
            'localStorage',
        );
        Object.defineProperty(window, 'localStorage', {
            configurable: true,
            get() {
                throw new DOMException('blocked', 'SecurityError');
            },
        });

        try {
            const { result } = renderHook(() => useUserWidgetsGate(['a']));

            await waitFor(() => expect(result.current.mode).toBe('run'));
        } finally {
            Object.defineProperty(window, 'localStorage', original!);
        }
    });
});
