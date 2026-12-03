import { useCallback, useState } from 'react';
import {
    revokeWidgetActivation,
    widgetActivationIsActive,
    type WidgetOverlayKind,
    type WidgetRevocation,
} from './gesture';
import { useWidgetFrame } from './user-gesture';

/**
 * Whether an overlay a widget controls (a Dialog, a menu or a popover given
 * `open`) is shown. The widget says what it wants with `open`, but:
 *
 * - The user can always close it: a widget that forgot `onOpenChange`, or
 *   ignores it, must not trap the page under a modal. It stays closed until
 *   the widget opens it again from a NEW user action: a close revokes the
 *   widget's activation (see gesture.ts), so neither this overlay, nor a
 *   remount of it under a new `key`, nor another overlay of the widget opens
 *   from the close itself, in its task or later. A fresh mount has no special
 *   status: it opens only under a live, unrevoked activation of its own
 *   widget.
 * - The widget only opens it inside a user action on THIS widget (a click, a
 *   menu item, an SDK control's callback, or the overlay's own trigger): the
 *   activation it needs belongs to the widget's frame (see gesture.ts), so an
 *   `open` that turns true on mount, in an effect, from a timer, or while the
 *   user acts on another widget is ignored, and a widget cannot cover the
 *   dashboard, or open it again and again after the user closed it, on its
 *   own.
 *
 * `open` undefined leaves the overlay to the user alone (the trigger opens
 * it, Escape or a click outside closes it); `open={false}` keeps it closed.
 * `changed` is what the overlay calls when the user opens or closes it; a
 * close says what it stops (`menus` for a menu item picked, `all` otherwise).
 */
export function useUserOpenable(
    open: boolean | undefined,
    kind: WidgetOverlayKind = 'overlay',
): {
    shown: boolean;
    changed: (next: boolean, revocation?: WidgetRevocation) => void;
} {
    const frame = useWidgetFrame();
    const [shown, setShown] = useState(false);
    const [lastOpen, setLastOpen] = useState<boolean | undefined>(undefined);
    let current = shown;

    if (open !== lastOpen) {
        setLastOpen(open);

        if (open !== undefined) {
            current = open && (shown || widgetActivationIsActive(frame, kind));
            setShown(current);
        }
    }

    const changed = useCallback(
        (next: boolean, revocation: WidgetRevocation = 'all') => {
            if (!next && frame !== null) {
                revokeWidgetActivation(frame, revocation);
            }

            setShown(next);
        },
        [frame],
    );

    // A widget that keeps it closed keeps it closed, trigger or not.
    return { shown: open !== false && current, changed };
}
