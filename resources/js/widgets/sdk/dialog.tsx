import { Badge as AppBadge } from '@/components/ui/badge';
import {
    Dialog as AppDialog,
    DialogContent as AppDialogContent,
    DialogDescription as AppDialogDescription,
    DialogHeader as AppDialogHeader,
    DialogTitle as AppDialogTitle,
} from '@/components/ui/dialog';
import {
    Drawer as AppDrawer,
    DrawerContent as AppDrawerContent,
    DrawerDescription as AppDrawerDescription,
    DrawerHeader as AppDrawerHeader,
    DrawerTitle as AppDrawerTitle,
} from '@/components/ui/drawer';
import { useIsMobile } from '@/hooks/use-mobile';
import { __ } from '@/utils/i18n';
import { type ComponentType, type ReactNode } from 'react';
import { useWidgetCallback } from './callbacks';
import { useUserOpenable } from './overlay-open';
import { oneOf, stringOf } from './props';
import { useOpenWidgetGesture } from './user-gesture';
import { PortalBoundary, WidgetScope } from './widget-scope';

const DIALOG_SIZES = ['md', 'sm', 'lg'] as const;

/** `lg` leaves room for a chart; `md` is the app's usual dialog. */
const DIALOG_WIDTH: Record<(typeof DIALOG_SIZES)[number], string> = {
    sm: 'sm:max-w-sm',
    md: 'sm:max-w-lg',
    lg: 'sm:max-w-3xl',
};

/**
 * A detail view over the dashboard: a dialog on a computer, a bottom drawer
 * on a phone, like the app's own. Always controlled: the widget keeps `open`
 * in its state, opens it from a `<Button onClick>` and closes it in
 * `onOpenChange(open)`, which the X, Escape, the overlay and the drawer's
 * swipe call with `false`. Its children are part of the widget's own tree,
 * drawn in a portal inside a `.wm-widget` scope, so they share its state,
 * classes, data and error boundary. The widget picks a `size` and nothing
 * else of the container: not where it is portaled, its layer, its overlay
 * or whether it can be dismissed. It only opens inside a user action on the
 * widget and the user can always close it: once closed, nothing of the
 * widget opens again until the user's next action on it (see
 * overlay-open.ts).
 *
 * What the SDK draws stays the SDK's: the title, the description, a "Custom
 * widget" badge next to the title and the close button sit outside the
 * widget's box, which clips what the widget paints and stacks it on its own
 * (WidgetScope), so no content of the widget can cover them or the page
 * around the dialog.
 */
export function Dialog({
    open,
    onOpenChange,
    title,
    description,
    size,
    className,
    children,
}: {
    open?: unknown;
    onOpenChange?: unknown;
    title?: unknown;
    description?: unknown;
    size?: unknown;
    className?: unknown;
    children?: ReactNode;
}) {
    const call = useWidgetCallback();
    const isMobile = useIsMobile();
    const isOpen = useUserOpenable(open === true);
    const changeOpen = (next: boolean) => {
        isOpen.changed(next);
        call(onOpenChange, next === true);
    };
    const heading = stringOf(title) ?? '';
    const subheading = stringOf(description) ?? null;
    // An explicit undefined tells Radix the missing description is on purpose.
    const describedBy =
        subheading === null ? { 'aria-describedby': undefined } : {};
    // Escape and a click outside close it without a click on the widget:
    // they open the gesture its onOpenChange(false) then runs in, one that
    // lets no overlay open (a close is never a new action).
    const closeGesture = useOpenWidgetGesture({ close: true });
    const closedByUser = {
        onEscapeKeyDown: closeGesture,
        onPointerDownOutside: closeGesture,
    };
    const body = <WidgetScope className={className}>{children}</WidgetScope>;

    if (isMobile) {
        return (
            <PortalBoundary>
                <AppDrawer open={isOpen.shown} onOpenChange={changeOpen}>
                    <AppDrawerContent
                        data-slot="widget-dialog"
                        {...describedBy}
                        {...closedByUser}
                    >
                        <AppDrawerHeader className="text-left group-data-[vaul-drawer-direction=bottom]/drawer-content:text-left">
                            <Heading
                                Title={AppDrawerTitle}
                                Description={AppDrawerDescription}
                                heading={heading}
                                subheading={subheading}
                            />
                        </AppDrawerHeader>
                        <div className="overflow-y-auto px-4 pb-6">{body}</div>
                    </AppDrawerContent>
                </AppDrawer>
            </PortalBoundary>
        );
    }

    return (
        <PortalBoundary>
            <AppDialog open={isOpen.shown} onOpenChange={changeOpen}>
                <AppDialogContent
                    data-slot="widget-dialog"
                    className={DIALOG_WIDTH[oneOf(size, DIALOG_SIZES)]}
                    {...describedBy}
                    {...closedByUser}
                >
                    <AppDialogHeader>
                        <Heading
                            Title={AppDialogTitle}
                            Description={AppDialogDescription}
                            heading={heading}
                            subheading={subheading}
                        />
                    </AppDialogHeader>
                    {body}
                </AppDialogContent>
            </AppDialog>
        </PortalBoundary>
    );
}

type TextPart = ComponentType<{ children?: ReactNode }>;

function Heading({
    Title,
    Description,
    heading,
    subheading,
}: {
    Title: TextPart;
    Description: TextPart;
    heading: string;
    subheading: string | null;
}) {
    return (
        <>
            {/* Room on the right for the dialog's close button. */}
            <div className="flex flex-wrap items-center gap-2 pr-6">
                <Title>{heading}</Title>
                <AppBadge
                    variant="outline"
                    data-slot="widget-dialog-badge"
                    className="font-normal text-muted-foreground"
                >
                    {__('Custom widget')}
                </AppBadge>
            </div>
            {subheading !== null && <Description>{subheading}</Description>}
        </>
    );
}
