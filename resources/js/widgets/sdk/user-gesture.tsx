import {
    createContext,
    type KeyboardEvent,
    type ReactNode,
    useCallback,
    useContext,
    useMemo,
} from 'react';
import {
    beginWidgetGesture,
    noteWidgetActivation,
    type WidgetGestureOptions,
} from './gesture';

/**
 * What the host lets a gesture of this widget do (`canNavigate`, its
 * dialogs), as `<UserWidget>` passes it to the click gesture. Without a host
 * (the MCP preview, which opens no gesture on a click either) the SDK
 * controls open none: a user action there only lets the widget show its own
 * overlays.
 *
 * Internal to the SDK: neither this context nor the hook below is exported
 * by sdk/index.ts or listed in validator/sdk-spec.ts, so widget code can
 * never reach the opener.
 */
const WidgetGestureHostContext = createContext<WidgetGestureOptions | null>(
    null,
);

export function WidgetGestureHost({
    canNavigate,
    openDialog,
    children,
}: WidgetGestureOptions & { children: ReactNode }) {
    const options = useMemo(
        () => ({ canNavigate, openDialog }),
        [canNavigate, openDialog],
    );

    return (
        <WidgetGestureHostContext.Provider value={options}>
            {children}
        </WidgetGestureHostContext.Provider>
    );
}

/** A React event, a DOM event, or the CustomEvent Radix wraps one in. */
export type UserEvent =
    | { nativeEvent?: { isTrusted?: boolean } }
    | Event
    | null
    | undefined;

const EventClass = globalThis.Event;
const CustomEventClass = globalThis.CustomEvent;

/** The browser's own event behind it. */
function nativeEventOf(event: UserEvent): unknown {
    if (CustomEventClass !== undefined && event instanceof CustomEventClass) {
        const detail: unknown = event.detail;
        const original =
            typeof detail === 'object' && detail !== null
                ? (detail as { originalEvent?: unknown }).originalEvent
                : undefined;

        return EventClass !== undefined && original instanceof EventClass
            ? original
            : event;
    }

    if (EventClass !== undefined && event instanceof EventClass) {
        return event;
    }

    return (event as { nativeEvent?: unknown } | null | undefined)?.nativeEvent;
}

/**
 * The event as the gate reads it: trusted only when the browser says the
 * user made it (`isTrusted === true`). Anything else (no event, an event a
 * script dispatched, `el.click()`, `el.blur()`) is untrusted, and opens no
 * gesture.
 */
function asGestureEvent(event: UserEvent): {
    nativeEvent: { isTrusted: boolean };
} {
    const native = nativeEventOf(event);
    const isTrusted =
        typeof native === 'object' &&
        native !== null &&
        (native as { isTrusted?: unknown }).isTrusted === true;

    return { nativeEvent: { isTrusted } };
}

/**
 * Opens a widget gesture for a user action that is not a click: a field
 * committed with Enter, Escape or by leaving it, a pick in a select's list, a
 * tab chosen with the arrow keys, a dialog closed with Escape or a click
 * outside. Called by the SDK right before it hands the new value to the
 * widget's callback, so what the callback does (`useWidgetState`'s setValue,
 * `wm.open`) counts as that action. Only a trusted event the SDK's own
 * control observed opens one, with the host's own options; it closes once
 * the event's dispatch is over, so code running on mount, in an effect or a
 * timer still has none.
 */
export function useOpenWidgetGesture(): (event: UserEvent) => void {
    const host = useContext(WidgetGestureHostContext);

    return useCallback(
        (event: UserEvent) => {
            const gestureEvent = asGestureEvent(event);

            if (host === null) {
                noteWidgetActivation(gestureEvent);
            } else {
                beginWidgetGesture(gestureEvent, host);
            }
        },
        [host],
    );
}

/**
 * Enter or Space on a menu item: it picks itself with `element.click()`,
 * which the browser does not mark as trusted, so that click alone would not
 * open a gesture. A native button's own keyboard click is trusted and needs
 * none of this. The keydown itself must be trusted (beginWidgetGesture
 * checks it).
 */
export function isKeyThatClicks(event: KeyboardEvent<Element>): boolean {
    return (
        (event.key === 'Enter' || event.key === ' ') &&
        event.target instanceof Element &&
        event.target.closest('[role^="menuitem"]') !== null
    );
}
