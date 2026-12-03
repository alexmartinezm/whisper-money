import {
    act,
    fireEvent,
    render,
    renderHook,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import { Component, type ReactNode, useEffect, useState } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useWidgetCallback } from './callbacks';
import { type WidgetEnv, WidgetSdkProvider } from './context';
import {
    beginWidgetGesture,
    currentWidgetGesture,
    endWidgetGesture,
    widgetActivationIsActive,
} from './gesture';
import * as sdk from './index';
import { MAX_WIDGET_TEXT_LENGTH } from './props';
import { type WidgetStateHost } from './state';
import {
    isKeyThatClicks,
    useOpenWidgetGesture,
    WidgetGestureHost,
} from './user-gesture';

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

/**
 * Mounted like the runtime does: inside `.wm-widget`, the SDK context and
 * the host's gesture options, with a click on it opening a gesture the way
 * `<UserWidget>` does for a real (trusted) click, inside the page's element
 * with `host`'s handlers. jsdom's own events are untrusted, so nothing else
 * opens one.
 */
function renderInWidget(
    children: ReactNode,
    state: WidgetStateHost = { values: {} },
    host: HostHandlers = {},
) {
    return render(
        <div data-testid="page" {...host}>
            <div
                className="wm-widget"
                data-testid="widget"
                onClickCapture={() => beginWidgetGesture()}
                onClick={endWidgetGesture}
            >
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
                        <WidgetGestureHost canNavigate={false}>
                            {children}
                        </WidgetGestureHost>
                    </WidgetSdkProvider>
                </Boundary>
            </div>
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

function clickOpen() {
    fireEvent.click(screen.getByRole('button', { name: 'Open' }));
}

/** Lets timers, and the gesture's own end, run. */
const nextTick = () =>
    act(() => new Promise((resolve) => setTimeout(resolve, 5)));

beforeEach(() => stubViewport({ phone: false }));
afterEach(async () => {
    // The gesture a test's click opened ends with the task, not the test.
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

        fireEvent.click(screen.getByRole('button', { name: 'More' }));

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
        act(() => screen.getByRole('menuitem', { name: 'See more' }).click());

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

    function opener(host: boolean) {
        return renderHook(() => useOpenWidgetGesture(), {
            wrapper: ({ children }) =>
                host ? (
                    <WidgetGestureHost canNavigate>
                        {children}
                    </WidgetGestureHost>
                ) : (
                    <>{children}</>
                ),
        }).result.current;
    }

    it('opens one, with the host options, only for a trusted event', () => {
        const open = opener(true);

        for (const untrusted of [
            undefined,
            null,
            {},
            { nativeEvent: {} },
            { nativeEvent: { isTrusted: false } },
            { nativeEvent: { isTrusted: 'true' } },
            new Event('blur'),
        ]) {
            open(untrusted as Parameters<typeof open>[0]);

            expect(currentWidgetGesture()).toBeNull();
            expect(widgetActivationIsActive()).toBe(false);
        }

        open({ nativeEvent: { isTrusted: true } });

        expect(currentWidgetGesture()).toEqual({
            canNavigate: true,
            openDialog: undefined,
        });
    });

    it('opens none without a host, only lets the widget show its overlays', () => {
        const open = opener(false);

        open({ nativeEvent: { isTrusted: true } });

        expect(currentWidgetGesture()).toBeNull();
        expect(widgetActivationIsActive()).toBe(true);
    });

    it('closes once the event is over', async () => {
        opener(true)({ nativeEvent: { isTrusted: true } });
        await nextTick();

        expect(currentWidgetGesture()).toBeNull();
        expect(widgetActivationIsActive()).toBe(false);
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
