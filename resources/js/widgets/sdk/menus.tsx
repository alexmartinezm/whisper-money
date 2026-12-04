import { Button as AppButton } from '@/components/ui/button';
import {
    DropdownMenu as AppDropdownMenu,
    DropdownMenuContent as AppDropdownMenuContent,
    DropdownMenuItem as AppDropdownMenuItem,
    DropdownMenuLabel as AppDropdownMenuLabel,
    DropdownMenuSeparator as AppDropdownMenuSeparator,
    DropdownMenuTrigger as AppDropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Popover as AppPopover,
    PopoverContent as AppPopoverContent,
    PopoverTrigger as AppPopoverTrigger,
} from '@/components/ui/popover';
import {
    type ComponentType,
    createContext,
    type ReactNode,
    type RefObject,
    useContext,
    useRef,
} from 'react';
import { useWidgetCallback } from './callbacks';
import { endWidgetGesture, type WidgetOverlayKind } from './gesture';
import { useUserOpenable } from './overlay-open';
import { BUTTON_SIZES, BUTTON_VARIANTS } from './primitives';
import { booleanOf, classNameOf, oneOf, stringOf } from './props';
import { PortalBoundary, WidgetScope } from './widget-scope';

/**
 * Menus and popovers for widgets. The trigger is a button the SDK draws (the
 * widget picks its variant and size, like `<Button>`), so no widget element
 * is ever handed to Radix as a child to clone. The content goes through a
 * portal into a `.wm-widget` scope (see WidgetScope); a click on it still
 * opens a widget gesture, because the runtime opens it in the capture phase
 * of the click, which React runs through the widget's tree. The widget picks
 * none of the container: not where it is portaled, its layer or whether it
 * is modal.
 */

interface RootProps {
    open?: unknown;
    onOpenChange?: unknown;
    children?: ReactNode;
}

type Root = ComponentType<{
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
    children?: ReactNode;
}>;

/**
 * Set by a menu's item as the user picks it, so the close that follows is
 * known for what it is: it stops the widget's menus only, and "See more" may
 * still open a Dialog.
 */
const MenuPickContext = createContext<RefObject<boolean> | null>(null);

/**
 * Opened and closed by the user unless the widget passes `open`; then
 * `onOpenChange(open)`. Like a Dialog, a widget's `open` only opens it inside
 * a user action on the widget, and the user can always close it; once closed,
 * nothing of the widget opens until the user's next action on it, except
 * that an item picked only stops menus (see overlay-open.ts).
 */
function overlayRoot(
    Component: Root,
    displayName: string,
    kind: WidgetOverlayKind,
) {
    const OverlayRoot = ({ open, onOpenChange, children }: RootProps) => {
        const call = useWidgetCallback();
        const isOpen = useUserOpenable(booleanOf(open), kind);
        const picked = useRef(false);

        return (
            <MenuPickContext.Provider value={picked}>
                <Component
                    open={isOpen.shown}
                    onOpenChange={(next) => {
                        const value = next === true;
                        const pick = picked.current;

                        picked.current = false;
                        isOpen.changed(value, pick ? 'menus' : 'all');
                        call(onOpenChange, value);
                    }}
                >
                    {children}
                </Component>
            </MenuPickContext.Provider>
        );
    };

    OverlayRoot.displayName = displayName;

    return OverlayRoot;
}

interface TriggerProps {
    variant?: unknown;
    size?: unknown;
    disabled?: unknown;
    className?: unknown;
    'aria-label'?: unknown;
    children?: ReactNode;
}

type Trigger = ComponentType<{ asChild?: boolean; children?: ReactNode }>;

/** A `<Button>` that opens the menu or popover around it. */
function overlayTrigger(Component: Trigger, displayName: string) {
    const OverlayTrigger = ({
        variant,
        size,
        disabled,
        className,
        'aria-label': ariaLabel,
        children,
    }: TriggerProps) => (
        <Component asChild>
            <AppButton
                type="button"
                variant={oneOf(variant, TRIGGER_VARIANTS)}
                size={oneOf(size, BUTTON_SIZES)}
                disabled={disabled === true}
                className={classNameOf(className)}
                aria-label={stringOf(ariaLabel)}
            >
                {children}
            </AppButton>
        </Component>
    );

    OverlayTrigger.displayName = displayName;

    return OverlayTrigger;
}

/** A trigger is an outline button unless the widget picks another variant. */
const TRIGGER_VARIANTS = ['outline', ...BUTTON_VARIANTS] as const;
const ALIGNS = ['center', 'start', 'end'] as const;
/** A row menu opens under its trigger, flush with its end. */
const MENU_ALIGNS = ['end', 'start', 'center'] as const;
const ITEM_VARIANTS = ['default', 'destructive'] as const;
const POPOVER_SIZES = ['md', 'sm', 'lg'] as const;
const SIDES = ['bottom', 'top', 'left', 'right'] as const;

export const Popover = overlayRoot(AppPopover, 'Popover', 'overlay');
export const PopoverTrigger = overlayTrigger(
    AppPopoverTrigger,
    'PopoverTrigger',
);

const POPOVER_WIDTHS = {
    md: 'w-72',
    sm: 'w-56',
    lg: 'w-96',
} as const;

/**
 * The popover's panel. Its width comes from `size` (sm, md, lg) because the
 * scope inside it measures its width from the panel, never from its content.
 */
export function PopoverContent({
    size,
    align,
    side,
    className,
    children,
}: {
    size?: unknown;
    align?: unknown;
    side?: unknown;
    className?: unknown;
    children?: ReactNode;
}) {
    const width = POPOVER_WIDTHS[oneOf(size, POPOVER_SIZES)];

    return (
        <PortalBoundary>
            <AppPopoverContent
                data-slot="widget-popover"
                align={oneOf(align, ALIGNS)}
                side={oneOf(side, SIDES)}
                className={`max-w-[calc(100vw-1rem)] ${width}`}
            >
                <WidgetScope className={className}>{children}</WidgetScope>
            </AppPopoverContent>
        </PortalBoundary>
    );
}

export const DropdownMenu = overlayRoot(
    AppDropdownMenu,
    'DropdownMenu',
    'menu',
);
export const DropdownMenuTrigger = overlayTrigger(
    AppDropdownMenuTrigger,
    'DropdownMenuTrigger',
);

/**
 * A menu hands focus back to its trigger as it closes, which would pull it
 * out of a dialog its item just opened ("See more" in a row menu) and leave
 * the keyboard on the page behind the modal.
 */
function keepFocusInOpenDialog(event: Event): void {
    if (
        document.querySelector('[data-slot="widget-dialog"][data-state="open"]')
    ) {
        event.preventDefault();
    }
}

export function DropdownMenuContent({
    align,
    side,
    children,
}: {
    align?: unknown;
    side?: unknown;
    children?: ReactNode;
}) {
    return (
        <PortalBoundary>
            <AppDropdownMenuContent
                data-slot="widget-dropdown-menu"
                align={oneOf(align, MENU_ALIGNS)}
                side={oneOf(side, SIDES)}
                onCloseAutoFocus={keepFocusInOpenDialog}
            >
                <WidgetScope as="menu">{children}</WidgetScope>
            </AppDropdownMenuContent>
        </PortalBoundary>
    );
}

/**
 * One action of the menu. `onSelect` is called with no arguments, from the
 * click (or Enter) that picks it, so `wm.open` and `wm.download` work there.
 * The gesture ends right after it: Radix picks the item inside a `flushSync`,
 * which makes React run every widget's pending effects as soon as `onSelect`
 * returns, still inside the click (see gesture.ts). The menu's close that
 * follows the pick stops only the widget's menus.
 */
export function DropdownMenuItem({
    onSelect,
    variant,
    disabled,
    className,
    children,
}: {
    onSelect?: unknown;
    variant?: unknown;
    disabled?: unknown;
    className?: unknown;
    children?: ReactNode;
}) {
    const call = useWidgetCallback();
    const pickedRef = useContext(MenuPickContext);

    return (
        <AppDropdownMenuItem
            variant={oneOf(variant, ITEM_VARIANTS)}
            disabled={disabled === true}
            className={classNameOf(className)}
            onSelect={() => {
                if (pickedRef !== null) {
                    pickedRef.current = true;
                }

                try {
                    call(onSelect);
                } finally {
                    endWidgetGesture();
                }
            }}
        >
            {children}
        </AppDropdownMenuItem>
    );
}

export function DropdownMenuLabel({
    className,
    children,
}: {
    className?: unknown;
    children?: ReactNode;
}) {
    return (
        <AppDropdownMenuLabel className={classNameOf(className)}>
            {children}
        </AppDropdownMenuLabel>
    );
}

export function DropdownMenuSeparator() {
    return <AppDropdownMenuSeparator />;
}
