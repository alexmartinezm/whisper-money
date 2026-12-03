import { useState } from 'react';
import { widgetActivationIsActive } from './gesture';

/**
 * Whether an overlay a widget controls (a Dialog, a menu or a popover given
 * `open`) is shown. The widget says what it wants with `open`, but:
 *
 * - The user can always close it: a widget that forgot `onOpenChange`, or
 *   ignores it, must not trap the page under a modal. It stays closed until
 *   the widget opens it again.
 * - The widget only opens it inside a user action on the widget (a click, a
 *   menu item, an SDK control's callback, or the overlay's own trigger): an
 *   `open` that turns true on mount, in an effect or from a timer is ignored,
 *   so a widget cannot cover the dashboard, or open it again and again after
 *   the user closed it, on its own.
 *
 * `open` undefined leaves the overlay to the user alone (the trigger opens
 * it, Escape or a click outside closes it); `open={false}` keeps it closed.
 * `changed` is what the overlay calls when the user opens or closes it.
 */
export function useUserOpenable(open: boolean | undefined): {
    shown: boolean;
    changed: (next: boolean) => void;
} {
    const [shown, setShown] = useState(false);
    const [lastOpen, setLastOpen] = useState<boolean | undefined>(undefined);
    let current = shown;

    if (open !== lastOpen) {
        setLastOpen(open);

        if (open !== undefined) {
            current = open && (shown || widgetActivationIsActive());
            setShown(current);
        }
    }

    // A widget that keeps it closed keeps it closed, trigger or not.
    return { shown: open !== false && current, changed: setShown };
}
