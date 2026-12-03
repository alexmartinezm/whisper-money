import {
    createContext,
    type KeyboardEvent,
    type ReactNode,
    type SyntheticEvent,
    useCallback,
    useContext,
    useMemo,
    useState,
} from 'react';
import {
    beginWidgetCallbackGesture,
    beginWidgetGesture,
    createWidgetFrameToken,
    endWidgetGesture,
    noteWidgetAction,
    type WidgetFrameToken,
    type WidgetGestureOptions,
} from './gesture';

/**
 * The frame a widget is mounted in (its per-mount token) and what the host
 * lets a gesture of it do (`canNavigate`, its dialogs). `options` null is a
 * host that offers no gesture (the MCP preview): a user action there only
 * lets the widget show its own overlays.
 *
 * Internal to the SDK: neither this context nor the hooks below are exported
 * by sdk/index.ts or listed in validator/sdk-spec.ts, so widget code can
 * never reach the token or the opener.
 */
interface WidgetGestureHostValue {
    frame: WidgetFrameToken;
    options: WidgetGestureOptions | null;
}

const WidgetGestureHostContext = createContext<WidgetGestureHostValue | null>(
    null,
);

export function WidgetGestureHost({
    frame,
    options,
    children,
}: WidgetGestureHostValue & { children: ReactNode }) {
    const value = useMemo(() => ({ frame, options }), [frame, options]);

    return (
        <WidgetGestureHostContext.Provider value={value}>
            {children}
        </WidgetGestureHostContext.Provider>
    );
}

/** The frame the calling SDK component is drawn in; null without a host. */
export function useWidgetFrame(): WidgetFrameToken | null {
    return useContext(WidgetGestureHostContext)?.frame ?? null;
}

type FrameEvent = SyntheticEvent<HTMLElement>;

/**
 * What the element a widget is mounted in (the dashboard's cell, the
 * preview's) needs: a token of its own for this mount, and the handlers that
 * open its gestures. A click opens one in the capture phase, before any
 * handler of the widget, and ends it once it has bubbled back; a portal ends
 * it on its way out (PortalBoundary). A pointer pressed or a key other than
 * Escape starts a new action, which lifts what a close of the user's stopped
 * (see gesture.ts). Render the widget inside `<WidgetGestureHost frame
 * options>` with the same `options`.
 */
export function useWidgetFrameGestures(options: WidgetGestureOptions | null): {
    frame: WidgetFrameToken;
    handlers: {
        onPointerDownCapture: (event: FrameEvent) => void;
        onClickCapture: (event: FrameEvent) => void;
        onKeyDownCapture: (event: KeyboardEvent<HTMLElement>) => void;
        onClick: () => void;
        onKeyDown: () => void;
    };
} {
    const [frame] = useState(createWidgetFrameToken);
    const handlers = useMemo(
        () => ({
            onPointerDownCapture: (event: FrameEvent) =>
                noteWidgetAction(event, frame),
            onClickCapture: (event: FrameEvent) =>
                beginWidgetGesture(event, frame, options),
            onKeyDownCapture: (event: KeyboardEvent<HTMLElement>) => {
                // Escape is how the user closes: never a new action.
                if (event.key !== 'Escape') {
                    noteWidgetAction(event, frame);
                }

                if (isKeyThatClicks(event)) {
                    beginWidgetGesture(event, frame, options);
                }
            },
            onClick: endWidgetGesture,
            onKeyDown: endWidgetGesture,
        }),
        [frame, options],
    );

    return { frame, handlers };
}

/** A React event, a DOM event, or the CustomEvent Radix wraps one in. */
export type UserEvent =
    | { nativeEvent?: { isTrusted?: boolean } }
    | Event
    | null
    | undefined;

/**
 * Opens a widget gesture for a user action that is not a click: a field
 * committed with Enter, Escape or by leaving it, a pick in a select's list, a
 * tab chosen with the arrow keys, a dialog closed with Escape or a click
 * outside. Called by the SDK right before it hands the new value to the
 * widget's callback, so what the callback does (`useWidgetState`'s setValue,
 * `wm.open`) counts as that action. Only a trusted event the SDK's own
 * control observed, while the browser dispatches it, opens one, with the
 * host's own options and for this widget's frame; it is seen only inside this
 * widget's SDK callbacks and ends with the event's dispatch, so code running
 * on mount, in an effect, a timer, or in another widget still has none (see
 * gesture.ts). `close`: the user is closing an overlay (Escape, a click
 * outside), which runs its `onOpenChange` in a gesture but lets no overlay
 * open.
 */
export function useOpenWidgetGesture({
    close = false,
}: { close?: boolean } = {}): (event: UserEvent) => void {
    const host = useContext(WidgetGestureHostContext);

    return useCallback(
        (event: UserEvent) => {
            if (host !== null) {
                beginWidgetCallbackGesture(
                    event,
                    host.frame,
                    host.options,
                    close,
                );
            }
        },
        [host, close],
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
