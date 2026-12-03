import { useCallback, useState } from 'react';
import { runWidgetCallback } from './gesture';
import { MAX_WIDGET_TEXT_LENGTH } from './props';
import { useWidgetFrame } from './user-gesture';

/** A value the SDK hands a widget's callback: a string or a boolean. */
export type WidgetCallbackValue = string | boolean;

/**
 * Calls a widget's callback on its behalf, the only way the SDK controls
 * call one (`onValueChange`, `onCheckedChange`, `onOpenChange`, `onCommit`,
 * `onSelect`, `onClick`).
 *
 * - It gets exactly what the SDK chose: nothing (`call(onSelect)`), or one
 *   value (`call(onValueChange, value)`) that is a string or a boolean by
 *   `typeof` (a string no longer than MAX_WIDGET_TEXT_LENGTH), checked here
 *   again whatever the caller passes. Never the event,
 *   an element, a second argument Radix hands its handlers, or a `this`: the
 *   function is called bare, so in a module `this` is undefined.
 * - Its return value is ignored: never awaited, never read, so a returned
 *   thenable or object runs nothing of the widget's in host code.
 * - What it throws is rethrown while rendering, so the widget's error
 *   boundary reports it like any other failure instead of it vanishing into
 *   the console.
 * - It runs as this widget's own: inside it, `wm.open`, `wm.download` and
 *   `useWidgetState`'s setter only see a gesture of the frame the control is
 *   drawn in, never one of another widget the user is acting on (see
 *   gesture.ts).
 *
 * It does nothing when the widget passed no function.
 */
export function useWidgetCallback(): (
    callback: unknown,
    ...value: [] | [WidgetCallbackValue]
) => void {
    const [failure, setFailure] = useState<{ error: unknown } | null>(null);
    const frame = useWidgetFrame();

    if (failure) {
        throw failure.error;
    }

    return useCallback(
        (callback: unknown, ...value: [] | [WidgetCallbackValue]) => {
            if (typeof callback !== 'function') {
                return;
            }

            const hasValue = value.length > 0;
            const passed = value[0];

            if (hasValue && !isCallbackValue(passed)) {
                return;
            }

            try {
                runWidgetCallback(frame, () => {
                    if (hasValue) {
                        callback(passed);
                    } else {
                        callback();
                    }
                });
            } catch (error) {
                setFailure({ error });
            }
        },
        [frame],
    );
}

function isCallbackValue(value: unknown): value is WidgetCallbackValue {
    return (
        typeof value === 'boolean' ||
        (typeof value === 'string' && value.length <= MAX_WIDGET_TEXT_LENGTH)
    );
}
