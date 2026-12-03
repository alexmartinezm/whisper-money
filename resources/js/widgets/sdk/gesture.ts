import { type WidgetDialogRequest } from './open-values';

/**
 * The user gesture the SDK's ways out of a widget (`wm.download`, `wm.open`,
 * `useWidgetState`'s setter) need, and the activation that lets a widget show
 * its own overlays: both come from a user action on ONE widget, and both are
 * as narrow as that action.
 *
 * The gesture lives only while the browser dispatches the trusted event that
 * opened it. It holds that native event and is live only while
 * `event.isTrusted === true` and `event.eventPhase !== 0` (the DOM sets the
 * phase back to NONE once the dispatch is over, whether or not something
 * stopped its propagation or threw): no timer keeps it, so a timer, a
 * MessageChannel message, a promise or an effect that runs once the action is
 * over has none. On top of that it ends explicitly where the SDK knows the
 * action is done: when a click has bubbled back to the widget's frame, when it
 * leaves a portal (PortalBoundary), right after a menu item's `onSelect`.
 *
 * It belongs to one widget frame: a per-mount token the host frame makes
 * (createWidgetFrameToken), which widget code can neither read nor forge (it
 * is held by the frame and an SDK-internal context, and compared by
 * identity). There are two kinds:
 *
 * - `event`: a click on the widget (or a key that clicks), opened by the
 *   frame in the capture phase. The widget's own handlers for that click run
 *   in it.
 * - `callback`: opened by an SDK control for the callback it calls next (a
 *   field committed, a select picked, a tab chosen with a key, a dialog
 *   closed with Escape or a click outside). It is seen only inside an SDK
 *   callback of the same frame (runWidgetCallback), never by code that merely
 *   runs during the event.
 *
 * Inside an SDK callback (useWidgetCallback) only a gesture of that callback's
 * own frame is seen, whatever its kind; `useWidgetState`'s setter and the
 * overlays check the frame themselves. `wm.open` and `wm.download` are
 * module-level functions shared by every widget and cannot know their caller:
 * outside an SDK callback they see an `event` gesture of whichever frame it
 * belongs to. The residual is code of another widget that React or a library
 * runs synchronously inside this widget's click handlers, before the click
 * bubbles back to the frame: in practice, passive effects React flushes
 * inside a `flushSync` a library calls from the click (Radix's menu item
 * selection does; the SDK ends the gesture right after the item's `onSelect`
 * for that reason). Nothing else of another widget runs inside the dispatch.
 *
 * The activation that lets a widget open its own overlays (a Dialog, a menu,
 * a popover given `open`) is per frame too, lasts the task of the user's
 * action (the render React flushes after a click's handler comes after the
 * dispatch), and grants nothing else. A user's close of one of the widget's
 * overlays (the X, Escape, a click or tap outside, a swipe, a menu item
 * picked) revokes it: no overlay of that widget opens again, a remount or a
 * second overlay included, until a NEW action on it starts (a pointer pressed
 * or a key other than Escape on the frame; the close itself is never one). A
 * menu item picked only stops menus: picking "See more" may still open a
 * Dialog.
 *
 * Only the host and the SDK's own controls open them: this module is not part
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

declare const FRAME_TOKEN: unique symbol;

/** One mounted widget frame, by identity. Holds nothing. */
export type WidgetFrameToken = { readonly [FRAME_TOKEN]: true };

export function createWidgetFrameToken(): WidgetFrameToken {
    return Object.freeze(Object.create(null)) as WidgetFrameToken;
}

/**
 * What an overlay is, for a close that only stops overlays of one kind: a
 * menu item the user picks closes its menu, and may still open a dialog.
 */
export type WidgetOverlayKind = 'overlay' | 'menu';

/** What a user's close stops from opening until a new action. */
export type WidgetRevocation = 'all' | 'menus';

interface GestureRecord {
    readonly event: Event;
    readonly frame: WidgetFrameToken;
    readonly kind: 'event' | 'callback';
    readonly gesture: Readonly<WidgetGesture>;
}

interface FrameActivation {
    /** Bumped by every grant, so an older grant's end leaves a newer one. */
    generation: number;
    active: boolean;
    /** What a user's close stopped, until a new action on the frame. */
    revoked: WidgetRevocation | null;
}

/** Taken when the SDK loads, before any widget runs. */
const EventClass = globalThis.Event;
const CustomEventClass = globalThis.CustomEvent;
const readEventPhase =
    EventClass === undefined
        ? undefined
        : Object.getOwnPropertyDescriptor(EventClass.prototype, 'eventPhase')
              ?.get;
const applyFunction = Reflect.apply;

let current: GestureRecord | null = null;

/** Outside an SDK callback; inside one, its frame (null without a host). */
const OUTSIDE_CALLBACK = Symbol('outside a widget callback');
let callbackFrame: WidgetFrameToken | null | typeof OUTSIDE_CALLBACK =
    OUTSIDE_CALLBACK;

const activations = new WeakMap<WidgetFrameToken, FrameActivation>();

/**
 * The browser's own event behind what a handler got: a React event's
 * `nativeEvent`, the `originalEvent` Radix wraps in its CustomEvents
 * (`onPointerDownOutside`, `onInteractOutside`), or the event itself. Null for
 * anything that is not a DOM Event.
 */
export function nativeEventOf(event: unknown): Event | null {
    if (EventClass === undefined) {
        return null;
    }

    if (CustomEventClass !== undefined && event instanceof CustomEventClass) {
        const detail: unknown = event.detail;
        const original =
            typeof detail === 'object' && detail !== null
                ? (detail as { originalEvent?: unknown }).originalEvent
                : undefined;

        return original instanceof EventClass ? original : event;
    }

    if (event instanceof EventClass) {
        return event;
    }

    const native =
        typeof event === 'object' && event !== null
            ? (event as { nativeEvent?: unknown }).nativeEvent
            : undefined;

    return native instanceof EventClass ? native : null;
}

/**
 * A user's event the browser is dispatching right now. Anything else (an
 * event a script dispatched, `el.click()`, `el.blur()`, one whose dispatch
 * is over) is not.
 */
function isLiveUserEvent(event: Event | null): event is Event {
    if (
        event === null ||
        event.isTrusted !== true ||
        readEventPhase === undefined
    ) {
        return false;
    }

    try {
        return applyFunction(readEventPhase, event, []) !== 0;
    } catch {
        return false;
    }
}

function activationOf(frame: WidgetFrameToken): FrameActivation {
    let activation = activations.get(frame);

    if (activation === undefined) {
        activation = { generation: 0, active: false, revoked: null };
        activations.set(frame, activation);
    }

    return activation;
}

/**
 * Lets the frame show its own overlays for the rest of this task: the render
 * React flushes after the handler comes after the dispatch (a click's
 * `setOpen(true)`), so this one outlives it, and grants nothing else.
 */
function grantActivation(frame: WidgetFrameToken): void {
    const activation = activationOf(frame);
    const generation = ++activation.generation;

    activation.active = true;
    setTimeout(() => {
        if (activation.generation === generation) {
            activation.active = false;
        }
    }, 0);
}

function openGesture(
    event: Event,
    frame: WidgetFrameToken,
    kind: GestureRecord['kind'],
    options: WidgetGestureOptions,
): void {
    current = {
        event,
        frame,
        kind,
        gesture: Object.freeze({
            canNavigate: options.canNavigate === true,
            openDialog: options.openDialog,
        }),
    };
}

/**
 * Called by the frame when a click on its widget starts (capture phase), or
 * a key that clicks a menu item. `options` null is a host that offers no
 * gesture (the MCP preview): the action only lets the widget show its own
 * overlays.
 */
export function beginWidgetGesture(
    event: unknown,
    frame: WidgetFrameToken,
    options: WidgetGestureOptions | null,
): void {
    const native = nativeEventOf(event);

    if (!isLiveUserEvent(native)) {
        return;
    }

    grantActivation(frame);

    if (options !== null) {
        openGesture(native, frame, 'event', options);
    }
}

/**
 * Called by an SDK control right before it calls the widget's callback for a
 * user action that is not a click (see user-gesture.tsx). A `close` (Escape
 * or a click outside a dialog) opens the gesture for its `onOpenChange` and
 * lets no overlay open.
 */
export function beginWidgetCallbackGesture(
    event: unknown,
    frame: WidgetFrameToken,
    options: WidgetGestureOptions | null,
    close: boolean,
): void {
    const native = nativeEventOf(event);

    if (!isLiveUserEvent(native)) {
        return;
    }

    if (!close) {
        grantActivation(frame);
    }

    if (options !== null) {
        openGesture(native, frame, 'callback', options);
    }
}

/**
 * A new action starts on the frame (a pointer pressed, a key other than
 * Escape): the overlays a close stopped may open again from it. The close
 * that follows in the same action (a press outside a dialog, which Radix
 * hears after the frame) stops them again.
 */
export function noteWidgetAction(
    event: unknown,
    frame: WidgetFrameToken,
): void {
    if (isLiveUserEvent(nativeEventOf(event))) {
        activationOf(frame).revoked = null;
    }
}

/**
 * The user closed one of the frame's overlays: nothing more (or no more
 * menus) of it opens until a new action on it, in this task or a later one.
 */
export function revokeWidgetActivation(
    frame: WidgetFrameToken,
    revocation: WidgetRevocation,
): void {
    const activation = activationOf(frame);

    activation.revoked =
        activation.revoked === 'all' || revocation === 'all' ? 'all' : 'menus';
}

/** Ends the gesture: the click is back at the frame, or left a portal. */
export function endWidgetGesture(): void {
    current = null;
}

/**
 * Whether the frame may show an overlay of that kind in this task: a live
 * activation of its own that no close of the user's has revoked.
 */
export function widgetActivationIsActive(
    frame: WidgetFrameToken | null,
    kind: WidgetOverlayKind = 'overlay',
): boolean {
    const activation = frame === null ? undefined : activations.get(frame);

    if (activation === undefined || !activation.active) {
        return false;
    }

    const revoked =
        activation.revoked === 'all' ||
        (activation.revoked === 'menus' && kind === 'menu');

    return !revoked && isUserActive();
}

/**
 * Runs a widget's callback on behalf of an SDK control of `frame`: inside it
 * only that frame's gesture is seen.
 */
export function runWidgetCallback(
    frame: WidgetFrameToken | null,
    run: () => void,
): void {
    const previous = callbackFrame;

    callbackFrame = frame;

    try {
        run();
    } finally {
        callbackFrame = previous;
    }
}

/**
 * The gesture the widget is handling right now, or null outside one. With a
 * frame (the code asking runs in that widget's tree), only a gesture of that
 * frame.
 */
export function currentWidgetGesture(
    frame?: WidgetFrameToken | null,
): WidgetGesture | null {
    const record = current;

    if (record === null || !isLiveUserEvent(record.event) || !isUserActive()) {
        return null;
    }

    if (frame !== undefined && record.frame !== frame) {
        return null;
    }

    const visible =
        callbackFrame === OUTSIDE_CALLBACK
            ? record.kind === 'event'
            : callbackFrame === record.frame;

    return visible ? record.gesture : null;
}

/**
 * Belt and braces where the browser can tell: the action must be a real one.
 * It never enables anything by itself, it only adds a requirement.
 */
function isUserActive(): boolean {
    const activation = (
        globalThis.navigator as { userActivation?: { isActive: boolean } }
    )?.userActivation;

    return activation === undefined || activation.isActive;
}
