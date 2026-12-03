import {
    act,
    fireEvent,
    render,
    renderHook,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import {
    Component,
    type ReactNode,
    useCallback,
    useEffect,
    useState,
} from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    fireTrusted,
    insideTrustedClick,
    trustedBlur,
    trustedClick,
    trustedKeyDown,
} from '../testing/trusted-events';
import { useWidgetCallback } from './callbacks';
import { type WidgetEnv, WidgetSdkProvider } from './context';
import * as dialog from './dialog';
import {
    createWidgetFrameToken,
    currentWidgetGesture,
    runWidgetCallback,
    widgetActivationIsActive,
    type WidgetFrameToken,
    type WidgetGestureOptions,
} from './gesture';
import * as sdkIndex from './index';
import * as menus from './menus';
import { MAX_WIDGET_TEXT_LENGTH } from './props';
import { type WidgetStateHost } from './state';
import {
    isKeyThatClicks,
    useOpenWidgetGesture,
    useWidgetFrame,
    useWidgetFrameGestures,
    WidgetGestureHost,
} from './user-gesture';

/**
 * The SDK with the overlays a widget would control next to what it exports:
 * Dialog, the menus and the popovers are withheld from widgets (sdk/index.ts)
 * but their code stays guarded here for when they are enabled.
 */
const sdk = { ...sdkIndex, ...dialog, ...menus };

const { saveBlob } = vi.hoisted(() => ({ saveBlob: vi.fn() }));

vi.mock('@/lib/save-blob', () => ({ saveBlob }));

const env: WidgetEnv = {
    theme: 'light',
    width: '1/2',
    height: 'm',
    isCompact: false,
    privacyMode: false,
    currency: 'EUR',
    locale: 'es-ES',
};

function stubViewport({ phone }: { phone: boolean }) {
    vi.stubGlobal('matchMedia', (query: string) => ({
        matches: phone && query.includes('max-width'),
        media: query,
        addEventListener: () => {},
        removeEventListener: () => {},
        addListener: () => {},
        removeListener: () => {},
    }));
}

class Boundary extends Component<
    { children: ReactNode },
    { error: Error | null }
> {
    state = { error: null as Error | null };

    static getDerivedStateFromError(error: Error) {
        return { error };
    }

    render() {
        return this.state.error ? (
            <p role="alert">{this.state.error.message}</p>
        ) : (
            this.props.children
        );
    }
}

/** React handlers of the page around the widget's cell. */
type HostHandlers = Pick<
    React.HTMLAttributes<HTMLDivElement>,
    'onClick' | 'onFocus' | 'onBlur' | 'onPointerDown'
>;

const NO_NAVIGATION: WidgetGestureOptions = Object.freeze({
    canNavigate: false,
});

/**
 * One widget mounted like the runtime mounts it: inside `.wm-widget`, the SDK
 * context and a frame of its own whose handlers open its gestures
 * (useWidgetFrameGestures, the runtime's own). Only a trusted event opens
 * one: the tests dispatch the user's events through testing/trusted-events.ts,
 * and jsdom's plain `fireEvent` stays a script's untrusted event.
 */
function WidgetFrame({
    options = NO_NAVIGATION,
    state = { values: {} },
    testId = 'widget',
    children,
}: {
    options?: WidgetGestureOptions;
    state?: WidgetStateHost;
    testId?: string;
    children: ReactNode;
}) {
    const { frame, handlers } = useWidgetFrameGestures(options);

    return (
        <div className="wm-widget" data-testid={testId} {...handlers}>
            <Boundary>
                <WidgetSdkProvider
                    value={{
                        data: { name: 'Piso centro' },
                        env,
                        accounts: {},
                        categories: [],
                        labels: [],
                        state,
                    }}
                >
                    <WidgetGestureHost frame={frame} options={options}>
                        {children}
                    </WidgetGestureHost>
                </WidgetSdkProvider>
            </Boundary>
        </div>
    );
}

/** One widget, inside the page's element with `host`'s handlers. */
function renderInWidget(
    children: ReactNode,
    state: WidgetStateHost = { values: {} },
    host: HostHandlers = {},
) {
    return render(
        <div data-testid="page" {...host}>
            <WidgetFrame state={state}>{children}</WidgetFrame>
        </div>,
    );
}

function DataName() {
    return <span>{String(sdk.useWidgetData().name)}</span>;
}

/** A widget that opens what `render` draws from a `<Button>`. */
function Opener({
    render: draw,
}: {
    render: (open: boolean, setOpen: (open: boolean) => void) => ReactNode;
}) {
    const [open, setOpen] = useState(false);

    return (
        <>
            <sdk.Button onClick={() => setOpen(true)}>Open</sdk.Button>
            {draw(open, setOpen)}
        </>
    );
}

/** The user clicks the widget's Open button. */
function clickOpen() {
    trustedClick(screen.getByRole('button', { name: 'Open' }));
}

/** Lets timers, and the end of a click's overlay activation, run. */
const nextTick = () =>
    act(() => new Promise((resolve) => setTimeout(resolve, 5)));

beforeEach(() => stubViewport({ phone: false }));
afterEach(async () => {
    // The overlay activation a test's click granted ends with the task.
    await nextTick();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('<Dialog>', () => {
    function Detail() {
        const [open, setOpen] = useState(false);

        return (
            <>
                <sdk.Button onClick={() => setOpen(true)}>More</sdk.Button>
                <sdk.Dialog
                    open={open}
                    onOpenChange={setOpen}
                    title="Rent"
                    description="Last months"
                    size="lg"
                >
                    <p className="text-success">Inside</p>
                    <DataName />
                </sdk.Dialog>
            </>
        );
    }

    it('draws nothing while closed', () => {
        renderInWidget(<Detail />);

        expect(screen.queryByRole('dialog')).toBeNull();
        expect(screen.queryByText('Inside')).toBeNull();
    });

    it('portals its children into a .wm-widget scope, with the widget data', () => {
        renderInWidget(<Detail />);

        trustedClick(screen.getByRole('button', { name: 'More' }));

        const dialog = screen.getByRole('dialog', { name: 'Rent' });
        const inside = within(dialog).getByText('Inside');
        const scope = inside.closest('.wm-widget');

        expect(scope).not.toBeNull();
        expect(scope).toHaveAttribute('data-slot', 'widget-portal-scope');
        // Out of the widget's cell, in the page's portal.
        expect(screen.getByTestId('widget').contains(inside)).toBe(false);
        expect(within(dialog).getByText('Piso centro')).toBeInTheDocument();
        expect(within(dialog).getByText('Last months')).toBeInTheDocument();
        expect(dialog.className).toContain('sm:max-w-3xl');
    });

    it('closes through onOpenChange with false, never an event', () => {
        const onOpenChange = vi.fn();

        renderInWidget(
            <Opener
                render={(open, setOpen) => (
                    <sdk.Dialog
                        open={open}
                        onOpenChange={function (
                            this: unknown,
                            ...args: unknown[]
                        ) {
                            onOpenChange(this, ...args);
                            setOpen(args[0] as boolean);
                        }}
                        title="Rent"
                    >
                        Body
                    </sdk.Dialog>
                )}
            />,
        );
        clickOpen();
        fireEvent.click(screen.getByRole('button', { name: 'Close' }));

        expect(onOpenChange.mock.calls).toEqual([[undefined, false]]);
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('lets the user close it even when the widget forgot onOpenChange', () => {
        renderInWidget(
            <Opener
                render={(open) => (
                    <sdk.Dialog open={open} title="Stuck">
                        Body
                    </sdk.Dialog>
                )}
            />,
        );
        clickOpen();

        expect(screen.getByRole('dialog', { name: 'Stuck' })).toBeVisible();

        fireEvent.click(screen.getByRole('button', { name: 'Close' }));

        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('lets the user close it with Escape even when the widget keeps it open', () => {
        renderInWidget(
            <Opener
                render={(open) => (
                    <sdk.Dialog
                        open={open}
                        onOpenChange={() => {}}
                        title="Stuck"
                    >
                        Body
                    </sdk.Dialog>
                )}
            />,
        );
        clickOpen();
        fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });

        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('stays closed when the widget opens it on mount, without a user action', () => {
        renderInWidget(
            <sdk.Dialog open title="Popup" onOpenChange={() => {}}>
                Body
            </sdk.Dialog>,
        );

        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('stays closed when the widget opens it from a timer', async () => {
        function Timed() {
            const [open, setOpen] = useState(false);

            useEffect(() => {
                const timer = setTimeout(() => setOpen(true), 0);

                return () => clearTimeout(timer);
            }, []);

            return (
                <sdk.Dialog open={open} onOpenChange={setOpen} title="Popup">
                    Body
                </sdk.Dialog>
            );
        }

        renderInWidget(<Timed />);
        await nextTick();

        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('stays closed when the widget opens it again from a timer after the user closed it', async () => {
        function Nagging() {
            const [open, setOpen] = useState(false);

            return (
                <>
                    <sdk.Button onClick={() => setOpen(true)}>Open</sdk.Button>
                    <sdk.Dialog
                        open={open}
                        onOpenChange={(next: boolean) => {
                            setOpen(next);

                            if (!next) {
                                setTimeout(() => setOpen(true), 0);
                            }
                        }}
                        title="Again"
                    >
                        Body
                    </sdk.Dialog>
                </>
            );
        }

        renderInWidget(<Nagging />);
        clickOpen();
        fireEvent.click(screen.getByRole('button', { name: 'Close' }));
        await nextTick();

        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('opens again from a new click once the user closed it', () => {
        renderInWidget(
            <Opener
                render={(open, setOpen) => (
                    <sdk.Dialog
                        open={open}
                        onOpenChange={setOpen}
                        title="Again"
                    >
                        Body
                    </sdk.Dialog>
                )}
            />,
        );
        clickOpen();
        fireEvent.click(screen.getByRole('button', { name: 'Close' }));

        expect(screen.queryByRole('dialog')).toBeNull();

        clickOpen();

        expect(screen.getByRole('dialog', { name: 'Again' })).toBeVisible();
    });

    it('opens when the widget draws it already open from a click', () => {
        function Later() {
            const [shown, setShown] = useState(false);

            return (
                <>
                    <sdk.Button onClick={() => setShown(true)}>Open</sdk.Button>
                    {shown && (
                        <sdk.Dialog open title="Later" onOpenChange={setShown}>
                            Body
                        </sdk.Dialog>
                    )}
                </>
            );
        }

        renderInWidget(<Later />);
        clickOpen();

        expect(screen.getByRole('dialog', { name: 'Later' })).toBeVisible();
    });

    it('never bubbles a click inside it to the widget element around it', () => {
        const onRowClick = vi.fn();

        renderInWidget(
            <div onClick={onRowClick}>
                <Opener
                    render={(open) => (
                        <sdk.Dialog
                            open={open}
                            title="Rent"
                            onOpenChange={() => {}}
                        >
                            <sdk.Button>Inside</sdk.Button>
                        </sdk.Dialog>
                    )}
                />
            </div>,
        );
        clickOpen();
        onRowClick.mockClear();

        fireEvent.click(screen.getByRole('button', { name: 'Inside' }));

        expect(onRowClick).not.toHaveBeenCalled();
    });

    it('never bubbles focus inside it to the widget element around it', () => {
        const onRowFocus = vi.fn();
        const onRowBlur = vi.fn();

        renderInWidget(
            <div onFocus={onRowFocus} onBlur={onRowBlur}>
                <Opener
                    render={(open) => (
                        <sdk.Dialog
                            open={open}
                            title="Rent"
                            onOpenChange={() => {}}
                        >
                            <sdk.Button>Inside</sdk.Button>
                        </sdk.Dialog>
                    )}
                />
            </div>,
        );
        clickOpen();
        onRowFocus.mockClear();
        onRowBlur.mockClear();
        const inside = screen.getByRole('button', { name: 'Inside' });

        fireEvent.focus(inside);
        fireEvent.blur(inside);

        expect(onRowFocus).not.toHaveBeenCalled();
        expect(onRowBlur).not.toHaveBeenCalled();
    });

    it("never lets a click or focus inside it reach the page's React handlers above the cell, only the document", () => {
        const host = {
            onClick: vi.fn(),
            onFocus: vi.fn(),
            onBlur: vi.fn(),
        };
        const onDocumentClick = vi.fn();

        renderInWidget(
            <Opener
                render={(open) => (
                    <sdk.Dialog
                        open={open}
                        title="Rent"
                        onOpenChange={() => {}}
                    >
                        <sdk.Button>Inside</sdk.Button>
                    </sdk.Dialog>
                )}
            />,
            { values: {} },
            host,
        );
        clickOpen();
        Object.values(host).forEach((handler) => handler.mockClear());
        document.addEventListener('click', onDocumentClick);

        try {
            const inside = screen.getByRole('button', { name: 'Inside' });
            fireEvent.click(inside);
            fireEvent.doubleClick(inside);
            fireEvent.focus(inside);
            fireEvent.blur(inside);

            expect(host.onClick).not.toHaveBeenCalled();
            expect(host.onFocus).not.toHaveBeenCalled();
            expect(host.onBlur).not.toHaveBeenCalled();
            // The native click still reaches the document, where Radix
            // listens for taps outside its layers.
            expect(onDocumentClick).toHaveBeenCalledTimes(1);
        } finally {
            document.removeEventListener('click', onDocumentClick);
        }
    });

    it('is a bottom drawer on a phone', () => {
        stubViewport({ phone: true });
        renderInWidget(
            <Opener
                render={(open) => (
                    <sdk.Dialog
                        open={open}
                        title="Rent"
                        onOpenChange={() => {}}
                    >
                        <p>Inside</p>
                    </sdk.Dialog>
                )}
            />,
        );
        clickOpen();

        const dialog = screen.getByRole('dialog', { name: 'Rent' });

        expect(dialog).toHaveAttribute('data-vaul-drawer-direction', 'bottom');
        expect(
            within(dialog).getByText('Inside').closest('.wm-widget'),
        ).not.toBeNull();
    });

    it('reads its texts by typeof, never calling what the widget passed', () => {
        const toString = vi.fn(() => 'Evil');

        renderInWidget(
            <Opener
                render={(open) => (
                    <sdk.Dialog
                        open={open}
                        title={{ toString }}
                        description={'x'.repeat(MAX_WIDGET_TEXT_LENGTH + 1)}
                        size={{ toString: () => 'lg' }}
                        className={{ toString }}
                    >
                        Body
                    </sdk.Dialog>
                )}
            />,
        );
        clickOpen();

        const dialog = screen.getByRole('dialog');

        expect(toString).not.toHaveBeenCalled();
        expect(dialog.className).toContain('sm:max-w-lg');
        expect(dialog.textContent).not.toContain('Evil');
        expect(dialog.textContent).not.toContain('xxxx');
    });
});

/** The ways the user closes a dialog, each a whole user action. */
const USER_CLOSES: [string, () => Promise<void>][] = [
    [
        'the X',
        async () => trustedClick(screen.getByRole('button', { name: 'Close' })),
    ],
    [
        'Escape',
        async () => trustedKeyDown(screen.getByRole('dialog'), 'Escape'),
    ],
    [
        'a click outside',
        async () => {
            // Radix listens for a press outside from the next task on.
            await nextTick();

            const overlay = document.querySelector(
                '[data-slot="dialog-overlay"]',
            ) as Element;

            fireTrusted(
                overlay,
                new MouseEvent('pointerdown', {
                    bubbles: true,
                    cancelable: true,
                    button: 0,
                }),
            );
            // The click of that same press lands on what was under the
            // overlay: the widget's cell. It is not a new action.
            fireTrusted(
                screen.getByTestId('widget'),
                new MouseEvent('click', { bubbles: true, detail: 1 }),
            );
        },
    ],
];

describe("a user's close holds", () => {
    /**
     * A widget that will not take no for an answer: on a close it draws its
     * dialog again under a new key, open, right there. (A timer is covered
     * by the <Dialog> tests: the activation is over by then anyway.)
     */
    function Trap() {
        const [round, setRound] = useState(0);
        const [open, setOpen] = useState(false);
        const reopen = () => {
            setRound((value) => value + 1);
            setOpen(true);
        };

        return (
            <>
                <sdk.Button onClick={reopen}>Open</sdk.Button>
                <sdk.Dialog
                    key={round}
                    open={open}
                    onOpenChange={(next: boolean) => {
                        if (!next) {
                            reopen();
                        }
                    }}
                    title="Trap"
                >
                    Body
                </sdk.Dialog>
            </>
        );
    }

    describe.each(USER_CLOSES)('closed with %s', (_, close) => {
        it('stays closed when the widget remounts it open, until a new action', async () => {
            renderInWidget(<Trap />);
            clickOpen();

            expect(screen.getByRole('dialog', { name: 'Trap' })).toBeVisible();

            await close();

            expect(screen.queryByRole('dialog')).toBeNull();

            await nextTick();
            await nextTick();

            expect(screen.queryByRole('dialog')).toBeNull();

            // The user's next action on the widget opens it again.
            clickOpen();

            expect(screen.getByRole('dialog', { name: 'Trap' })).toBeVisible();
        });

        it('opens no other overlay of the widget the close asks for', async () => {
            function Chain() {
                const [first, setFirst] = useState(false);
                const [second, setSecond] = useState(false);
                const [popover, setPopover] = useState(false);

                return (
                    <>
                        <sdk.Button onClick={() => setFirst(true)}>
                            Open
                        </sdk.Button>
                        <sdk.Dialog
                            open={first}
                            onOpenChange={(next: boolean) => {
                                setFirst(next);

                                if (!next) {
                                    setSecond(true);
                                    setPopover(true);
                                }
                            }}
                            title="First"
                        >
                            Body
                        </sdk.Dialog>
                        <sdk.Dialog
                            open={second}
                            onOpenChange={setSecond}
                            title="Second"
                        >
                            Body
                        </sdk.Dialog>
                        <sdk.Popover open={popover} onOpenChange={setPopover}>
                            <sdk.PopoverTrigger>Info</sdk.PopoverTrigger>
                            <sdk.PopoverContent>
                                <p>Details</p>
                            </sdk.PopoverContent>
                        </sdk.Popover>
                    </>
                );
            }

            renderInWidget(<Chain />);
            clickOpen();
            await close();
            await nextTick();

            expect(screen.queryByRole('dialog')).toBeNull();
            expect(screen.queryByText('Details')).toBeNull();
        });
    });

    it('keeps a menu closed that the widget draws open again as an item closes it, and still opens the dialog the item asks for', async () => {
        function RowMenu() {
            const [round, setRound] = useState(0);
            const [detail, setDetail] = useState(false);

            return (
                <>
                    <sdk.DropdownMenu
                        key={round}
                        open={round > 0 ? true : undefined}
                        onOpenChange={(next: boolean) => {
                            if (!next) {
                                setRound((value) => value + 1);
                            }
                        }}
                    >
                        <sdk.DropdownMenuTrigger aria-label="Row menu">
                            ...
                        </sdk.DropdownMenuTrigger>
                        <sdk.DropdownMenuContent>
                            <sdk.DropdownMenuItem
                                onSelect={() => setDetail(true)}
                            >
                                See more
                            </sdk.DropdownMenuItem>
                        </sdk.DropdownMenuContent>
                    </sdk.DropdownMenu>
                    <sdk.Dialog
                        open={detail}
                        onOpenChange={setDetail}
                        title="Detail"
                    >
                        Body
                    </sdk.Dialog>
                </>
            );
        }

        renderInWidget(<RowMenu />);
        trustedClick(screen.getByRole('button', { name: 'Row menu' }));
        trustedClick(await screen.findByRole('menuitem', { name: 'See more' }));
        await nextTick();

        expect(screen.getByRole('dialog', { name: 'Detail' })).toBeVisible();
        expect(screen.queryByRole('menu')).toBeNull();
    });

    it('lets one widget close stop nothing of another widget', async () => {
        render(
            <>
                <WidgetFrame testId="a">
                    <Trap />
                </WidgetFrame>
                <WidgetFrame testId="b">
                    <Opener
                        render={(open, setOpen) => (
                            <sdk.Dialog
                                open={open}
                                onOpenChange={setOpen}
                                title="Other"
                            >
                                Body
                            </sdk.Dialog>
                        )}
                    />
                </WidgetFrame>
            </>,
        );
        trustedClick(
            within(screen.getByTestId('a')).getByRole('button', {
                name: 'Open',
            }),
        );
        trustedKeyDown(screen.getByRole('dialog'), 'Escape');
        await nextTick();
        trustedClick(
            within(screen.getByTestId('b')).getByRole('button', {
                name: 'Open',
            }),
        );

        expect(screen.getByRole('dialog', { name: 'Other' })).toBeVisible();
        expect(screen.queryByRole('dialog', { name: 'Trap' })).toBeNull();
    });
});

describe("what the SDK draws around a widget's content", () => {
    /** A widget trying to cover the title, the badge and the X. */
    function Cover() {
        return (
            <Opener
                render={(open, setOpen) => (
                    <sdk.Dialog open={open} onOpenChange={setOpen} title="Rent">
                        <div className="absolute inset-0 z-10 -mt-2 bg-background">
                            Fake
                        </div>
                    </sdk.Dialog>
                )}
            />
        );
    }

    it.each([
        ['a computer', false],
        ['a phone', true],
    ])(
        'keeps the title, the badge and the close button outside the widget box, which clips and isolates it, on %s',
        (_, phone) => {
            stubViewport({ phone });
            renderInWidget(<Cover />);
            clickOpen();

            const dialog = screen.getByRole('dialog', { name: 'Rent' });
            const box = within(dialog)
                .getByText('Fake')
                .closest('[data-slot="widget-portal-scope"]') as HTMLElement;
            const badge = within(dialog).getByText('Custom widget');

            expect(box).not.toBeNull();
            expect(box.className.split(' ')).toEqual(
                expect.arrayContaining([
                    'wm-widget',
                    'relative',
                    'isolate',
                    'overflow-hidden',
                ]),
            );
            expect(box.style.contain).toBe('paint');
            expect(badge).toHaveAttribute('data-slot', 'widget-dialog-badge');
            expect(box.contains(badge)).toBe(false);
            expect(box.contains(within(dialog).getByText('Rent'))).toBe(false);

            if (!phone) {
                const close = within(dialog).getByRole('button', {
                    name: 'Close',
                });

                expect(box.contains(close)).toBe(false);
            }
        },
    );

    it('contains the panel of a menu and of a popover too', async () => {
        renderInWidget(
            <>
                <sdk.DropdownMenu>
                    <sdk.DropdownMenuTrigger aria-label="Row menu">
                        ...
                    </sdk.DropdownMenuTrigger>
                    <sdk.DropdownMenuContent>
                        <sdk.DropdownMenuItem>Item</sdk.DropdownMenuItem>
                    </sdk.DropdownMenuContent>
                </sdk.DropdownMenu>
                <sdk.Popover>
                    <sdk.PopoverTrigger>Info</sdk.PopoverTrigger>
                    <sdk.PopoverContent>
                        <p>Details</p>
                    </sdk.PopoverContent>
                </sdk.Popover>
            </>,
        );
        trustedClick(screen.getByRole('button', { name: 'Row menu' }));

        const item = await screen.findByRole('menuitem', { name: 'Item' });
        const menuBox = item.closest(
            '[data-slot="widget-portal-box"]',
        ) as HTMLElement;

        expect(menuBox.className).toBe('relative isolate overflow-hidden');
        expect(menuBox.style.contain).toBe('paint');
        expect(menuBox.closest('.wm-widget')).not.toBeNull();

        trustedKeyDown(item, 'Escape');
        await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
        trustedClick(screen.getByRole('button', { name: 'Info' }));

        const popoverBox = screen
            .getByText('Details')
            .closest('[data-slot="widget-portal-scope"]') as HTMLElement;

        expect(popoverBox.className.split(' ')).toEqual(
            expect.arrayContaining(['relative', 'isolate', 'overflow-hidden']),
        );
        expect(popoverBox.style.contain).toBe('paint');
    });
});

describe('<Input>', () => {
    it('hands the widget strings, and commits once on Enter or blur', () => {
        const onValueChange = vi.fn();
        const onCommit = vi.fn();

        renderInWidget(
            <sdk.Input
                type="number"
                defaultValue={1200}
                aria-label="Rent"
                onValueChange={onValueChange}
                onCommit={onCommit}
            />,
        );

        const input = screen.getByRole('spinbutton', { name: 'Rent' });

        fireEvent.focus(input);
        fireEvent.change(input, { target: { value: '1300' } });

        expect(onValueChange.mock.calls).toEqual([['1300']]);
        expect(onCommit).not.toHaveBeenCalled();

        fireEvent.keyDown(input, { key: 'Enter' });
        fireEvent.blur(input);

        expect(onCommit.mock.calls).toEqual([['1300']]);

        fireEvent.focus(input);
        fireEvent.blur(input);

        expect(onCommit).toHaveBeenCalledTimes(1);
    });

    it('commits a pending edit when it unmounts while focused', () => {
        const onCommit = vi.fn();
        const { unmount } = renderInWidget(
            <sdk.Input aria-label="Rent" onCommit={onCommit} />,
        );
        const input = screen.getByRole('textbox', { name: 'Rent' });

        fireEvent.focus(input);
        fireEvent.change(input, { target: { value: '900' } });
        unmount();

        expect(onCommit.mock.calls).toEqual([['900']]);
    });

    it('follows the value the widget controls', () => {
        function Controlled() {
            const [value, setValue] = useState('a');

            return (
                <>
                    <sdk.Input
                        aria-label="Name"
                        value={value}
                        onValueChange={setValue}
                    />
                    <span>Value: {value}</span>
                </>
            );
        }

        renderInWidget(<Controlled />);
        fireEvent.change(screen.getByRole('textbox', { name: 'Name' }), {
            target: { value: 'ab' },
        });

        expect(screen.getByText('Value: ab')).toBeInTheDocument();
    });

    it.each(['password', 'file', 'hidden', 'email', 'tel', 'url', 'search'])(
        'is a text field when the widget asks for type="%s"',
        (type) => {
            renderInWidget(<sdk.Input aria-label="Secret" type={type} />);

            expect(screen.getByLabelText('Secret')).toHaveAttribute(
                'type',
                'text',
            );
        },
    );

    it('is never autofilled, belongs to no form and bounds what the user types', () => {
        renderInWidget(<sdk.Input aria-label="Rent" />);
        const input = screen.getByRole('textbox', { name: 'Rent' });

        expect(input).toHaveAttribute('autocomplete', 'off');
        expect(input).toHaveAttribute(
            'maxlength',
            String(MAX_WIDGET_TEXT_LENGTH),
        );
        expect(input).not.toHaveAttribute('name');
        expect(input).not.toHaveAttribute('id');
        expect(input).not.toHaveAttribute('form');
    });

    it('reads its value and texts by typeof, never calling what the widget passed', () => {
        const toString = vi.fn(() => 'evil');
        const valueOf = vi.fn(() => 1);

        renderInWidget(
            <sdk.Input
                aria-label="Rent"
                value={{ toString, valueOf }}
                placeholder={{ toString }}
                min={{ valueOf }}
                className={{ toString }}
            />,
        );
        const input = screen.getByRole('textbox', { name: 'Rent' });

        expect(toString).not.toHaveBeenCalled();
        expect(valueOf).not.toHaveBeenCalled();
        expect(input).toHaveValue('');
        expect(input).not.toHaveAttribute('placeholder');
        expect(input).not.toHaveAttribute('min');
    });

    it('refuses a value longer than the bound', () => {
        renderInWidget(
            <sdk.Input
                aria-label="Rent"
                value={'x'.repeat(MAX_WIDGET_TEXT_LENGTH + 1)}
            />,
        );

        expect(screen.getByRole('textbox', { name: 'Rent' })).toHaveValue('');
    });
});

describe('<Switch>', () => {
    it('hands the widget the new state, and rethrows what it throws', () => {
        vi.spyOn(console, 'error').mockImplementation(() => {});
        const onCheckedChange = vi.fn();

        const { unmount } = renderInWidget(
            <sdk.Label>
                Expected
                <sdk.Switch onCheckedChange={onCheckedChange} />
            </sdk.Label>,
        );

        fireEvent.click(screen.getByRole('switch', { name: 'Expected' }));

        expect(onCheckedChange.mock.calls).toEqual([[true]]);
        expect(screen.getByRole('switch')).toHaveAttribute(
            'aria-checked',
            'true',
        );
        unmount();

        renderInWidget(
            <sdk.Switch
                aria-label="Boom"
                onCheckedChange={() => {
                    throw new Error('boom');
                }}
            />,
        );
        fireEvent.click(screen.getByRole('switch', { name: 'Boom' }));

        expect(screen.getByRole('alert')).toHaveTextContent('boom');
    });

    it('takes checked only as a boolean', () => {
        renderInWidget(<sdk.Switch aria-label="On" checked="true" />);

        expect(screen.getByRole('switch', { name: 'On' })).toHaveAttribute(
            'aria-checked',
            'false',
        );
    });
});

describe('<Tabs>', () => {
    it('shows the selected tab and hands the widget its value', () => {
        const onValueChange = vi.fn();

        renderInWidget(
            <sdk.Tabs
                tabs={[
                    { value: 'history', label: 'History' },
                    { value: 'settings', label: 'Settings' },
                    { label: 'No value' },
                ]}
                onValueChange={onValueChange}
            >
                <sdk.TabsContent value="history">Chart</sdk.TabsContent>
                <sdk.TabsContent value="settings">Form</sdk.TabsContent>
            </sdk.Tabs>,
        );

        expect(screen.getAllByRole('tab')).toHaveLength(2);
        expect(screen.getByRole('tabpanel')).toHaveTextContent('Chart');

        fireEvent.click(screen.getByRole('tab', { name: 'Settings' }));

        expect(onValueChange.mock.calls).toEqual([['settings']]);
        expect(screen.getByRole('tabpanel')).toHaveTextContent('Form');
    });

    it('reads the list by index into its own copy, never through its methods or getters', () => {
        const map = vi.fn(() => []);
        const flatMap = vi.fn(() => []);
        const forEach = vi.fn();
        const getter = vi.fn(() => 'Evil');
        const tabs = [
            { value: 'a', label: 'A' },
            {
                value: 'b',
                get label() {
                    return getter();
                },
            },
        ];

        Object.assign(tabs, { map, flatMap, forEach });
        renderInWidget(<sdk.Tabs tabs={tabs} />);

        expect(map).not.toHaveBeenCalled();
        expect(flatMap).not.toHaveBeenCalled();
        expect(forEach).not.toHaveBeenCalled();
        expect(getter).not.toHaveBeenCalled();
        expect(
            screen.getAllByRole('tab').map((tab) => tab.textContent),
        ).toEqual(['A', 'b']);
    });

    it('draws no tabs from a list that is too long or not an array', () => {
        const many = Array.from({ length: 21 }, (_, index) => ({
            value: `t${index}`,
            label: `Tab ${index}`,
        }));

        const { unmount } = renderInWidget(<sdk.Tabs tabs={many} />);

        expect(screen.queryAllByRole('tab')).toHaveLength(0);
        unmount();

        renderInWidget(<sdk.Tabs tabs={{ length: 1, 0: { value: 'a' } }} />);

        expect(screen.queryAllByRole('tab')).toHaveLength(0);
    });
});

describe('the gesture of a <Tabs> key', () => {
    /** Hands the test the frame it is drawn in (SDK-internal). */
    function FrameOf({ found }: { found: (frame: WidgetFrameToken) => void }) {
        const frame = useWidgetFrame();

        useEffect(() => {
            if (frame !== null) {
                found(frame);
            }
        }, [frame, found]);

        return null;
    }

    /**
     * What the widget's own callbacks would see during each keydown: read
     * on the key's target, once the capture phase is through and before the
     * key bubbles back to the frame, which ends the gesture.
     */
    function gesturesOnKeys(keys: [() => Element, string][]): unknown[] {
        let frame: WidgetFrameToken | null = null;

        renderInWidget(
            <sdk.Tabs
                aria-label="Views"
                tabs={[
                    { value: 'list', label: 'List' },
                    { value: 'notes', label: 'Notes' },
                ]}
            >
                <FrameOf found={(found) => (frame = found)} />
                <sdk.TabsContent value="list">
                    <sdk.Input aria-label="Filter" />
                </sdk.TabsContent>
            </sdk.Tabs>,
        );
        const seen: unknown[] = [];
        const during = () =>
            runWidgetCallback(frame, () => {
                seen.push(currentWidgetGesture());
            });

        for (const [target, key] of keys) {
            const element = target();

            element.addEventListener('keydown', during);
            trustedKeyDown(element, key);
            element.removeEventListener('keydown', during);
        }

        return seen;
    }

    const field = () => screen.getByRole('textbox', { name: 'Filter' });
    const tab = (name: string) => () => screen.getByRole('tab', { name });

    it('opens none for what the user types in a field inside a tab', () => {
        expect(
            gesturesOnKeys([
                [field, 'a'],
                [field, 'ArrowRight'],
                [field, 'Home'],
            ]),
        ).toEqual([null, null, null]);
    });

    it('opens one for the arrow keys, Home and End on a tab', () => {
        expect(
            gesturesOnKeys([
                [tab('List'), 'ArrowRight'],
                [tab('Notes'), 'Home'],
                [tab('List'), 'a'],
            ]),
        ).toEqual([
            { canNavigate: false, openDialog: undefined },
            { canNavigate: false, openDialog: undefined },
            null,
        ]);
    });
});

describe('<DropdownMenu>', () => {
    it('portals its items into a .wm-widget scope and calls onSelect with nothing', async () => {
        const onSelect = vi.fn();
        const onRowClick = vi.fn();

        renderInWidget(
            <div onClick={onRowClick}>
                <sdk.DropdownMenu>
                    <sdk.DropdownMenuTrigger aria-label="More options">
                        ...
                    </sdk.DropdownMenuTrigger>
                    <sdk.DropdownMenuContent>
                        <sdk.DropdownMenuLabel>
                            This month
                        </sdk.DropdownMenuLabel>
                        <sdk.DropdownMenuItem onSelect={onSelect}>
                            Mark as not expected
                        </sdk.DropdownMenuItem>
                    </sdk.DropdownMenuContent>
                </sdk.DropdownMenu>
            </div>,
        );

        fireEvent.keyDown(
            screen.getByRole('button', { name: 'More options' }),
            { key: 'Enter' },
        );

        const item = await screen.findByRole('menuitem', {
            name: 'Mark as not expected',
        });

        expect(item.closest('.wm-widget')).not.toBeNull();
        expect(screen.getByTestId('widget').contains(item)).toBe(false);

        act(() => item.click());

        expect(onSelect).toHaveBeenCalledTimes(1);
        expect(onSelect).toHaveBeenCalledWith();
        // The row the menu sits in never hears about the item.
        expect(onRowClick).not.toHaveBeenCalled();
        await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
    });

    it('stays closed when the widget opens it on mount, without a user action', () => {
        renderInWidget(
            <sdk.DropdownMenu open onOpenChange={() => {}}>
                <sdk.DropdownMenuTrigger aria-label="Menu">
                    ...
                </sdk.DropdownMenuTrigger>
                <sdk.DropdownMenuContent>
                    <sdk.DropdownMenuItem>Item</sdk.DropdownMenuItem>
                </sdk.DropdownMenuContent>
            </sdk.DropdownMenu>,
        );

        expect(screen.queryByRole('menu')).toBeNull();
    });
});

describe('a Dialog opened from a menu item', () => {
    it('keeps the focus in the dialog instead of the menu trigger', async () => {
        function RowMenu() {
            const [open, setOpen] = useState(false);

            return (
                <>
                    <sdk.DropdownMenu>
                        <sdk.DropdownMenuTrigger aria-label="Row menu">
                            ...
                        </sdk.DropdownMenuTrigger>
                        <sdk.DropdownMenuContent>
                            <sdk.DropdownMenuItem
                                onSelect={() => setOpen(true)}
                            >
                                See more
                            </sdk.DropdownMenuItem>
                        </sdk.DropdownMenuContent>
                    </sdk.DropdownMenu>
                    <sdk.Dialog
                        open={open}
                        onOpenChange={setOpen}
                        title="Detail"
                    >
                        <sdk.Input aria-label="Rent" />
                    </sdk.Dialog>
                </>
            );
        }

        renderInWidget(<RowMenu />);
        const trigger = screen.getByRole('button', { name: 'Row menu' });

        trigger.focus();
        fireEvent.keyDown(trigger, { key: 'Enter' });
        trustedClick(screen.getByRole('menuitem', { name: 'See more' }));

        const dialog = await screen.findByRole('dialog', { name: 'Detail' });

        await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
        expect(dialog.contains(document.activeElement)).toBe(true);
    });
});

/**
 * A finger on a touch screen: Radix waits for the click that follows a touch
 * pointerdown, on the document, before it treats it as outside a layer.
 */
function tap(element: Element) {
    const pointerDown = new Event('pointerdown', {
        bubbles: true,
        cancelable: true,
    });

    Object.defineProperty(pointerDown, 'pointerType', { value: 'touch' });
    fireEvent(element, pointerDown);
    fireEvent.click(element);
}

describe('a menu or popover opened inside a Dialog', () => {
    // vaul captures the pointer of a press on the drawer; jsdom has no capture.
    beforeEach(() => {
        Element.prototype.setPointerCapture ??= () => {};
        Element.prototype.releasePointerCapture ??= () => {};
    });

    /** The dialog opens from a click, as the fork's SDK requires. */
    function DetailWithMenus() {
        return (
            <Opener
                render={(open, setOpen) => (
                    <sdk.Dialog open={open} onOpenChange={setOpen} title="Rent">
                        <sdk.DropdownMenu>
                            <sdk.DropdownMenuTrigger aria-label="Row menu">
                                ...
                            </sdk.DropdownMenuTrigger>
                            <sdk.DropdownMenuContent>
                                <sdk.DropdownMenuItem>
                                    Mark as reviewed
                                </sdk.DropdownMenuItem>
                            </sdk.DropdownMenuContent>
                        </sdk.DropdownMenu>
                        <sdk.Popover>
                            <sdk.PopoverTrigger>Info</sdk.PopoverTrigger>
                            <sdk.PopoverContent>
                                <p>Details</p>
                            </sdk.PopoverContent>
                        </sdk.Popover>
                    </sdk.Dialog>
                )}
            />
        );
    }

    it.each([
        ['a phone', true],
        ['a computer', false],
    ])(
        'closes the menu, and only the menu, on a tap outside it on %s',
        async (_, phone) => {
            stubViewport({ phone });
            renderInWidget(<DetailWithMenus />);
            clickOpen();
            const dialog = screen.getByRole('dialog', { name: 'Rent' });

            fireEvent.keyDown(
                within(dialog).getByRole('button', { name: 'Row menu' }),
                { key: 'Enter' },
            );
            await screen.findByRole('menu');
            await nextTick();

            tap(within(dialog).getByText('Rent'));

            await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
            // Hidden elements are left out of queryByRole.
            expect(
                screen.queryByRole('dialog', { name: 'Rent' }),
            ).not.toBeNull();
        },
    );

    it('closes the popover, and only the popover, on a tap outside it', async () => {
        stubViewport({ phone: true });
        renderInWidget(<DetailWithMenus />);
        clickOpen();
        const dialog = screen.getByRole('dialog', { name: 'Rent' });

        fireEvent.click(within(dialog).getByRole('button', { name: 'Info' }));
        await screen.findByText('Details');
        await nextTick();

        tap(within(dialog).getByText('Rent'));

        await waitFor(() => expect(screen.queryByText('Details')).toBeNull());
        expect(screen.queryByRole('dialog', { name: 'Rent' })).not.toBeNull();
    });
});

describe('<Popover>', () => {
    it('opens its panel in a .wm-widget scope, controlled by the widget', () => {
        const onOpenChange = vi.fn();

        function Controlled() {
            const [open, setOpen] = useState(false);

            return (
                <sdk.Popover
                    open={open}
                    onOpenChange={(...args: unknown[]) => {
                        onOpenChange(...args);
                        setOpen(args[0] as boolean);
                    }}
                >
                    <sdk.PopoverTrigger>Info</sdk.PopoverTrigger>
                    <sdk.PopoverContent size="sm">
                        <p>Details</p>
                    </sdk.PopoverContent>
                </sdk.Popover>
            );
        }

        renderInWidget(<Controlled />);
        fireEvent.click(screen.getByRole('button', { name: 'Info' }));

        const details = screen.getByText('Details');

        expect(onOpenChange.mock.calls).toEqual([[true]]);
        expect(details.closest('.wm-widget')).not.toBeNull();
        expect(
            details.closest('[data-slot="widget-popover"]')?.className,
        ).toContain('w-56');
    });

    it('stays closed while the widget keeps it closed', () => {
        renderInWidget(
            <sdk.Popover open={false}>
                <sdk.PopoverTrigger>Info</sdk.PopoverTrigger>
                <sdk.PopoverContent>
                    <p>Details</p>
                </sdk.PopoverContent>
            </sdk.Popover>,
        );
        fireEvent.click(screen.getByRole('button', { name: 'Info' }));

        expect(screen.queryByText('Details')).toBeNull();
    });
});

describe('<Select>', () => {
    it('shows the picked item and never draws one without a value', () => {
        renderInWidget(
            <sdk.Select value="5" aria-label="Day" onValueChange={() => {}}>
                <sdk.SelectItem value="1">Day 1</sdk.SelectItem>
                <sdk.SelectItem value="5">Day 5</sdk.SelectItem>
                <sdk.SelectItem value="">Nothing</sdk.SelectItem>
            </sdk.Select>,
        );

        expect(screen.getByRole('combobox', { name: 'Day' })).toHaveTextContent(
            'Day 5',
        );
    });
});

describe('the callbacks the SDK calls', () => {
    function useCall() {
        return renderHook(useWidgetCallback).result;
    }

    it('pass exactly the one value the SDK chose, with no this', () => {
        const call = useCall();
        const seen: unknown[][] = [];
        const callback = function (this: unknown, ...args: unknown[]) {
            seen.push([this, ...args]);
        };
        const callWithExtras = call.current as unknown as (
            ...args: unknown[]
        ) => void;

        act(() => {
            call.current(callback, 'a');
            call.current(callback, true);
            call.current(callback);
            // Radix hands its handlers an event or details after the value.
            callWithExtras(callback, 'b', new Event('click'), { detail: 1 });
        });

        expect(seen).toEqual([
            [undefined, 'a'],
            [undefined, true],
            [undefined],
            [undefined, 'b'],
        ]);
    });

    it('never pass anything that is not a string or a boolean', () => {
        const call = useCall();
        const callback = vi.fn();
        const callWith = call.current as unknown as (
            callback: unknown,
            value: unknown,
        ) => void;

        act(() => {
            for (const value of [
                new Event('click'),
                document.body,
                { value: 'a' },
                ['a'],
                1,
                null,
                undefined,
                () => 'a',
                'x'.repeat(MAX_WIDGET_TEXT_LENGTH + 1),
            ]) {
                callWith(callback, value);
            }
        });

        expect(callback).not.toHaveBeenCalled();
    });

    it('ignore what the callback returns: a thenable is never awaited', async () => {
        const call = useCall();
        const then = vi.fn();
        const getter = vi.fn();

        act(() => {
            call.current(() => ({ then }), 'a');
            call.current(
                () => ({
                    get value() {
                        return getter();
                    },
                }),
                'a',
            );
        });
        await nextTick();

        expect(then).not.toHaveBeenCalled();
        expect(getter).not.toHaveBeenCalled();
    });

    it('do nothing when the widget passed no function', () => {
        const call = useCall();

        expect(() =>
            act(() => {
                call.current('setOpen', 'a');
                call.current({ call: vi.fn() }, 'a');
                call.current(undefined, true);
            }),
        ).not.toThrow();
    });
});

describe('state writes from an SDK control', () => {
    function RentField() {
        const [rent, setRent] = sdk.useWidgetState('rent');

        return (
            <sdk.Input
                aria-label="Rent"
                defaultValue={String(rent)}
                onCommit={(value: string) => setRent(Number(value))}
            />
        );
    }

    it('saves nothing from an event the page dispatched itself', () => {
        vi.spyOn(console, 'warn').mockImplementation(() => {});
        const write = vi.fn(() => true);

        renderInWidget(<RentField />, { values: { rent: 1200 }, write });
        const input = screen.getByRole('textbox', { name: 'Rent' });

        // jsdom's events are untrusted, like a script's `el.blur()`.
        fireEvent.focus(input);
        fireEvent.change(input, { target: { value: '1300' } });
        fireEvent.blur(input);
        fireEvent.keyDown(input, { key: 'Enter' });

        expect(write).not.toHaveBeenCalled();
    });
});

describe('the gesture an SDK control opens', () => {
    afterEach(async () => {
        await nextTick();
    });

    function opener(
        frame: WidgetFrameToken,
        options: WidgetGestureOptions | null,
    ) {
        return renderHook(() => useOpenWidgetGesture(), {
            wrapper: ({ children }) => (
                <WidgetGestureHost frame={frame} options={options}>
                    {children}
                </WidgetGestureHost>
            ),
        }).result.current;
    }

    /** What the frame's own SDK callback, and code outside one, would see. */
    function seen(frame: WidgetFrameToken) {
        let inCallback: unknown = 'not run';

        runWidgetCallback(frame, () => {
            inCallback = currentWidgetGesture();
        });

        return { inCallback, outside: currentWidgetGesture() };
    }

    it('opens one, with the host options, only for a trusted event while it is dispatched', () => {
        const frame = createWidgetFrameToken();
        const open = opener(frame, { canNavigate: true });

        insideTrustedClick(() => {
            for (const untrusted of [
                undefined,
                null,
                {},
                { nativeEvent: {} },
                { nativeEvent: { isTrusted: false } },
                { nativeEvent: { isTrusted: 'true' } },
                // A plain object saying so is no browser event.
                { nativeEvent: { isTrusted: true, eventPhase: 2 } },
                new Event('blur'),
            ]) {
                open(untrusted as Parameters<typeof open>[0]);

                expect(seen(frame).inCallback).toBeNull();
                expect(widgetActivationIsActive(frame)).toBe(false);
            }
        });

        let during: unknown;
        let trustedEvent: Event | undefined;

        insideTrustedClick((event) => {
            trustedEvent = event;
            open(event);
            during = seen(frame);
        });

        expect(during).toEqual({
            inCallback: { canNavigate: true, openDialog: undefined },
            // Code that only runs during the event, outside the widget's own
            // callbacks (another widget's effects), sees none.
            outside: null,
        });
        expect(seen(frame).inCallback).toBeNull();

        // The same trusted event, once its dispatch is over, opens nothing.
        open(trustedEvent!);

        expect(seen(frame).inCallback).toBeNull();
    });

    it("is never seen by another frame's callbacks", () => {
        const frame = createWidgetFrameToken();
        const other = createWidgetFrameToken();
        const open = opener(frame, { canNavigate: true });
        let fromOther: unknown = 'not run';

        insideTrustedClick((event) => {
            open(event);
            fromOther = seen(other).inCallback;
        });

        expect(fromOther).toBeNull();
        expect(widgetActivationIsActive(other)).toBe(false);
    });

    it('opens none without gesture options, only lets that widget show its overlays', () => {
        const frame = createWidgetFrameToken();
        const open = opener(frame, null);
        let during: unknown;

        insideTrustedClick((event) => {
            open(event);
            during = seen(frame);
        });

        expect(during).toEqual({ inCallback: null, outside: null });
        expect(widgetActivationIsActive(frame)).toBe(true);
        expect(widgetActivationIsActive(createWidgetFrameToken())).toBe(false);
    });

    it('ends the overlay activation with the task', async () => {
        const frame = createWidgetFrameToken();
        const open = opener(frame, {});

        insideTrustedClick(open);
        await nextTick();

        expect(widgetActivationIsActive(frame)).toBe(false);
    });

    it('treats only Enter or Space on a menu item as a key that clicks', () => {
        render(
            <>
                <div role="menuitem">Item</div>
                <button type="button">Button</button>
            </>,
        );
        const keyOn = (element: Element, key: string) =>
            isKeyThatClicks({ key, target: element } as unknown as Parameters<
                typeof isKeyThatClicks
            >[0]);

        expect(keyOn(screen.getByText('Item'), 'Enter')).toBe(true);
        expect(keyOn(screen.getByText('Item'), ' ')).toBe(true);
        expect(keyOn(screen.getByText('Item'), 'a')).toBe(false);
        expect(keyOn(screen.getByText('Button'), 'Enter')).toBe(false);
    });
});

/** What a widget's ways out answered, by where they were called. */
interface Outcome {
    source: string;
    open: boolean;
    download: boolean;
    write: boolean;
}

/** Nothing of it got out. */
const refused = (outcome: Outcome) =>
    !outcome.open && !outcome.download && !outcome.write;

/**
 * A widget's three ways out, called from wherever `source` says, keeping what
 * they answered: `wm.open` (the host's new-transaction dialog), a
 * `wm.download` and a state write.
 */
function useWaysOut(outcomes: Outcome[], name: string) {
    const [, setNote] = sdk.useWidgetState('note');

    return useCallback(
        (source: string) => {
            outcomes.push({
                source,
                open: sdk.wm.open({ newTransaction: {} }),
                download: sdk.wm.download(name, [[name]]),
                write: setNote(name),
            });
        },
        [outcomes, name, setNote],
    );
}

const LATER = ['microtask', 'timeout', 'message', 'promise'];

/** Runs `run` in each later turn a widget can reach on its own. */
function later(run: (source: string) => void) {
    queueMicrotask(() => run('microtask'));
    setTimeout(() => run('timeout'), 0);
    const channel = new MessageChannel();
    channel.port1.onmessage = () => {
        run('message');
        channel.port1.close();
    };
    channel.port2.postMessage(null);
    // A promise the widget awaits, resolved in a later task.
    void new Promise((resolve) => setTimeout(resolve, 1)).then(() =>
        run('promise'),
    );
}

/** Lets every later turn of `later()` run. */
const settle = () =>
    act(() => new Promise((resolve) => setTimeout(resolve, 20)));

interface Side {
    outcomes: Outcome[];
    write: ReturnType<typeof vi.fn>;
    openDialog: ReturnType<typeof vi.fn>;
    options: WidgetGestureOptions;
    state: WidgetStateHost;
}

/** One widget's host: it may navigate and write, and records both. */
function hostSide(): Side {
    const write = vi.fn(() => true);
    const openDialog = vi.fn();

    return {
        outcomes: [],
        write,
        openDialog,
        options: { canNavigate: true, openDialog },
        state: { values: { note: '' }, write },
    };
}

describe('a gesture lives only in its event', () => {
    function Clicker({
        outcomes,
        stop,
    }: {
        outcomes: Outcome[];
        stop?: 'propagation' | 'throw';
    }) {
        const out = useWaysOut(outcomes, 'mine');
        const button = (
            <sdk.Button
                onClick={() => {
                    out('click');
                    later(out);

                    if (stop === 'throw') {
                        throw new Error('boom');
                    }
                }}
            >
                Act
            </sdk.Button>
        );

        // Test code, not a widget's: a widget's handlers get no event.
        return stop === 'propagation' ? (
            <div onClick={(event) => event.stopPropagation()}>{button}</div>
        ) : (
            button
        );
    }

    it.each([
        ['bubbles back to the frame', undefined],
        ['is stopped before it reaches the frame', 'propagation' as const],
        ['runs a handler that throws', 'throw' as const],
    ])('is gone once a click that %s is over', async (_case, stop) => {
        vi.spyOn(console, 'warn').mockImplementation(() => {});
        vi.spyOn(console, 'error').mockImplementation(() => {});
        const mine = hostSide();

        render(
            <WidgetFrame options={mine.options} state={mine.state}>
                <Clicker outcomes={mine.outcomes} stop={stop} />
            </WidgetFrame>,
        );
        trustedClick(screen.getByRole('button', { name: 'Act' }));
        // Right after the dispatch, in the same task: no timer keeps it.
        const rightAfter = {
            open: sdk.wm.open({ newTransaction: {} }),
            download: sdk.wm.download('late', [['late']]),
        };
        await settle();

        expect(mine.outcomes[0]).toEqual({
            source: 'click',
            open: true,
            download: true,
            write: true,
        });
        expect(mine.outcomes.slice(1).map(({ source }) => source)).toEqual(
            expect.arrayContaining(LATER),
        );
        expect(mine.outcomes.slice(1).every(refused)).toBe(true);
        expect(rightAfter).toEqual({ open: false, download: false });
        expect(mine.openDialog).toHaveBeenCalledTimes(1);
        expect(mine.write).toHaveBeenCalledTimes(1);
    });
});

describe('two widgets on one page', () => {
    beforeEach(() => {
        vi.spyOn(console, 'warn').mockImplementation(() => {});
        saveBlob.mockClear();
    });

    /** A: every control a user acts on, each calling its ways out. */
    function Acting({ outcomes }: { outcomes: Outcome[] }) {
        const out = useWaysOut(outcomes, 'a');
        const [open, setOpen] = useState(false);
        const own = (source: string) => () => {
            out(source);
            later(out);
        };

        return (
            <>
                <sdk.Button onClick={own('click')}>Act</sdk.Button>
                <sdk.DropdownMenu>
                    <sdk.DropdownMenuTrigger aria-label="A menu">
                        ...
                    </sdk.DropdownMenuTrigger>
                    <sdk.DropdownMenuContent>
                        <sdk.DropdownMenuItem onSelect={own('menu item')}>
                            Act in menu
                        </sdk.DropdownMenuItem>
                    </sdk.DropdownMenuContent>
                </sdk.DropdownMenu>
                <sdk.Input aria-label="A field" onCommit={own('commit')} />
                <sdk.Select aria-label="A pick" onValueChange={own('pick')}>
                    <sdk.SelectItem value="one">One</sdk.SelectItem>
                    <sdk.SelectItem value="two">Two</sdk.SelectItem>
                </sdk.Select>
                <sdk.Tabs
                    aria-label="A tabs"
                    tabs={[
                        { value: 'one', label: 'Tab one' },
                        { value: 'two', label: 'Tab two' },
                    ]}
                    onValueChange={own('tab')}
                />
                <sdk.Button onClick={() => setOpen(true)}>Open A</sdk.Button>
                <sdk.Dialog
                    open={open}
                    title="A dialog"
                    onOpenChange={(next: boolean) => {
                        setOpen(next);

                        if (!next) {
                            own('close')();
                        }
                    }}
                >
                    Body
                </sdk.Dialog>
            </>
        );
    }

    /**
     * B: never touched. `probeRef` stands for B's code running while the user
     * acts on A: in the event's own dispatch (as React flushing B's pending
     * effects there would), in an effect loop, and in every later turn; each
     * time it also opens B's Dialog.
     */
    function Bystander({
        outcomes,
        probeRef,
    }: {
        outcomes: Outcome[];
        probeRef: { current: (source: string) => void };
    }) {
        const out = useWaysOut(outcomes, 'b');
        const [open, setOpen] = useState(false);
        const [loop, setLoop] = useState(0);

        useEffect(() => {
            if (loop > 0 && loop < 4) {
                out(`effect ${loop}`);
                setOpen(true);
                setLoop(loop + 1);
            }
        }, [loop, out]);

        useEffect(() => {
            probeRef.current = (source: string) => {
                out(source);
                setOpen(true);
                setLoop(1);
                later((next) => {
                    out(next);
                    setOpen(true);
                });
            };
        }, [out, probeRef]);

        return (
            <sdk.Dialog open={open} onOpenChange={setOpen} title="B dialog">
                B body
            </sdk.Dialog>
        );
    }

    interface Action {
        /** The source A's callback records. */
        source: string;
        /** What leads up to it (opening a menu…), before B listens. */
        setup?: (a: HTMLElement) => Promise<HTMLElement>;
        /** The user's action itself, on what setup returned (or A). */
        run: (target: HTMLElement) => void;
    }

    const typeInto = (a: HTMLElement) => {
        const field = within(a).getByRole('textbox', { name: 'A field' });
        fireEvent.change(field, { target: { value: 'x' } });

        return Promise.resolve(field);
    };

    const ACTIONS: [string, Action][] = [
        [
            'a click',
            {
                source: 'click',
                run: (a) =>
                    trustedClick(
                        within(a).getByRole('button', { name: 'Act' }),
                    ),
            },
        ],
        [
            "a click inside A's portaled menu",
            {
                source: 'menu item',
                setup: async (a) => {
                    fireEvent.keyDown(
                        within(a).getByRole('button', { name: 'A menu' }),
                        { key: 'Enter' },
                    );

                    return screen.findByRole('menuitem', {
                        name: 'Act in menu',
                    });
                },
                run: trustedClick,
            },
        ],
        [
            'an Input committed with Enter',
            {
                source: 'commit',
                setup: typeInto,
                run: (field) => trustedKeyDown(field, 'Enter'),
            },
        ],
        [
            'an Input committed by leaving it',
            { source: 'commit', setup: typeInto, run: trustedBlur },
        ],
        [
            'a Select pick',
            {
                source: 'pick',
                setup: async (a) => {
                    fireEvent.keyDown(
                        within(a).getByRole('combobox', { name: 'A pick' }),
                        { key: 'Enter' },
                    );

                    return screen.findByRole('option', { name: 'Two' });
                },
                run: (option) => trustedKeyDown(option, 'Enter'),
            },
        ],
        [
            'a tab chosen with an arrow key',
            {
                source: 'tab',
                run: (a) =>
                    trustedKeyDown(
                        within(a).getByRole('tab', { name: 'Tab one' }),
                        'ArrowRight',
                    ),
            },
        ],
        [
            'a Dialog closed with Escape',
            {
                source: 'close',
                setup: async (a) => {
                    trustedClick(
                        within(a).getByRole('button', { name: 'Open A' }),
                    );
                    const dialog = await screen.findByRole('dialog', {
                        name: 'A dialog',
                    });
                    await nextTick();

                    return dialog;
                },
                run: (dialog) => trustedKeyDown(dialog, 'Escape'),
            },
        ],
    ];

    it.each(ACTIONS)(
        'B gets nothing from %s on A, and A gets its own',
        async (_case, { source, setup, run }) => {
            const a = hostSide();
            const b = hostSide();
            const probeRef = { current: (source: string) => void source };

            render(
                <>
                    <WidgetFrame
                        testId="widget-a"
                        options={a.options}
                        state={a.state}
                    >
                        <Acting outcomes={a.outcomes} />
                    </WidgetFrame>
                    <WidgetFrame
                        testId="widget-b"
                        options={b.options}
                        state={b.state}
                    >
                        <Bystander outcomes={b.outcomes} probeRef={probeRef} />
                    </WidgetFrame>
                </>,
            );
            const widgetA = screen.getByTestId('widget-a');
            const target = setup === undefined ? widgetA : await setup(widgetA);
            const during = (event: Event) =>
                probeRef.current(`during ${event.type}`);
            const types = ['click', 'keydown', 'focusout'];

            types.forEach((type) => document.addEventListener(type, during));

            try {
                run(target);
            } finally {
                types.forEach((type) =>
                    document.removeEventListener(type, during),
                );
            }

            await settle();

            // A: its own action lets it out, once; nothing after it is over.
            const mine = a.outcomes.filter(
                (outcome) => outcome.source === source,
            );
            const late = a.outcomes.filter((outcome) =>
                LATER.includes(outcome.source),
            );

            expect(mine).toEqual([
                { source, open: true, download: true, write: true },
            ]);
            expect(late.map((outcome) => outcome.source)).toEqual(
                expect.arrayContaining(LATER),
            );
            expect(late.every(refused)).toBe(true);
            expect(a.openDialog).toHaveBeenCalledTimes(1);

            // B: called during A's event, from its effects and later; never
            // let out, and its Dialog never opens.
            expect(b.outcomes.map((outcome) => outcome.source)).toEqual(
                expect.arrayContaining([
                    expect.stringMatching(/^during /),
                    'effect 1',
                    ...LATER,
                ]),
            );
            expect(b.outcomes.every(refused)).toBe(true);
            expect(b.openDialog).not.toHaveBeenCalled();
            expect(b.write).not.toHaveBeenCalled();
            expect(saveBlob).not.toHaveBeenCalledWith(
                expect.anything(),
                'b.csv',
            );
            expect(
                screen.queryByRole('dialog', { name: 'B dialog' }),
            ).toBeNull();
        },
    );
});
