import { type WidgetDialogRequest } from './open-values';

/**
 * The user gesture the SDK's ways out of a widget (`wm.download`, `wm.open`,
 * `useWidgetState`'s setter) need: a user action on the widget.
 * `<UserWidget>` opens it in the capture phase of a click (or a key that
 * clicks) and closes it once the click has bubbled back; the SDK controls
 * open it for the trusted event behind their callbacks (a field committed, a
 * select picked: see user-gesture.tsx). A call made outside one (on mount,
 * from a timer, from an effect that runs once the action is over) is
 * refused. The gate is exactly as wide as the event's dispatch: any code that
 * runs synchronously inside it is inside the gate too.
 *
 * Only the host and the SDK's own controls open it: this module is not part
 * of the SDK a widget links against (sdk/index.ts does not export it,
 * validator/sdk-spec.ts does not list it), so widget code can neither open a
 * gesture nor read one.
 */
export interface WidgetGesture {
    /**
     * The host lets this widget take the user to another page. Off unless
     * the host says so: a dashboard being edited and the MCP preview never do.
     */
    canNavigate: boolean;
    /**
     * Opens one of the app's dialogs (new transaction, import) over the
     * page. Only the host gives it, never the widget; absent where the host
     * has none to offer. The SDK calls it with a request it built itself from
     * validated values: the widget never holds this function.
     */
    openDialog?: OpenWidgetDialog;
}

export type OpenWidgetDialog = (request: WidgetDialogRequest) => void;

export interface WidgetGestureOptions {
    canNavigate?: boolean;
    openDialog?: OpenWidgetDialog;
}

let current: WidgetGesture | null = null;

/**
 * Whether a user action on a widget is being handled in the task that is
 * running: its event, the handlers it runs and the render React flushes
 * right after it. Unlike the gesture it outlives the click's bubbling (the
 * render a click's `setOpen(true)` causes comes after it), and it lets a
 * widget do one thing only: show an overlay of its own (a Dialog, a menu)
 * it controls. See overlay-open.ts.
 */
let activated = false;

type UserEventLike = { nativeEvent?: { isTrusted?: boolean } };

/**
 * Called by the runtime when a click on a widget starts (capture phase). The
 * timeout is the backstop: it fires once the whole dispatch is over, even if
 * a widget's handler threw before the click bubbled back.
 */
export function beginWidgetGesture(
    event?: UserEventLike,
    options: WidgetGestureOptions = {},
): void {
    // A click the page dispatched itself (`el.click()`) is not the user's.
    if (event?.nativeEvent?.isTrusted === false) {
        return;
    }

    current = {
        canNavigate: options.canNavigate === true,
        openDialog: options.openDialog,
    };
    activated = true;
    setTimeout(closeWidgetActivation, 0);
}

/**
 * A user action on a widget where the host offers no gesture (the MCP
 * preview): it lets the widget show its own overlays in that action, and
 * nothing that leads out of the widget.
 */
export function noteWidgetActivation(event?: UserEventLike): void {
    if (event?.nativeEvent?.isTrusted === false) {
        return;
    }

    activated = true;
    setTimeout(closeWidgetActivation, 0);
}

function closeWidgetActivation(): void {
    current = null;
    activated = false;
}

/** Called by the runtime once that click has bubbled back to the widget. */
export function endWidgetGesture(): void {
    current = null;
}

/** Whether a user action on a widget is being handled in this task. */
export function widgetActivationIsActive(): boolean {
    return activated && isUserActive();
}

/** The click the widget is handling right now, or null outside one. */
export function currentWidgetGesture(): WidgetGesture | null {
    return current !== null && isUserActive() ? current : null;
}

/** Belt and braces where the browser can tell: the action must be a real one. */
function isUserActive(): boolean {
    const activation = (
        globalThis.navigator as { userActivation?: { isActive: boolean } }
    )?.userActivation;

    return activation === undefined || activation.isActive;
}
