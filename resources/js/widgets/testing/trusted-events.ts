import { act } from '@testing-library/react';
import { createRequire } from 'node:module';

/**
 * Test-only: the user's own events, for the widget gesture gate.
 *
 * jsdom marks every event a test dispatches as untrusted, as a browser does
 * for a script's `el.click()` (`dispatchEvent` resets `isTrusted` to false),
 * and the gate refuses those. These helpers dispatch the way jsdom dispatches
 * its own trusted events (`fireAnEvent`: the target's internal `_dispatch`,
 * with the event's `isTrusted` set), so the code under test reads
 * `event.isTrusted` and `event.eventPhase` exactly as in a browser: true and
 * live while the event is dispatched, NONE once the dispatch is over. Nothing
 * of the gate itself is mocked. jsdom's plain `fireEvent` stays a script's
 * untrusted event.
 */

/**
 * jsdom's own lookup from a DOM wrapper to its implementation object, the one
 * `fireAnEvent` uses. jsdom 31 keeps the implementation in a private field,
 * so only jsdom's module can read it; the environment loaded that same module.
 */
const { implForWrapper } = createRequire(import.meta.url)(
    'jsdom/lib/generated/idl/utils.js',
) as { implForWrapper: (wrapper: object) => object | null };

/** jsdom's implementation object behind a DOM wrapper. */
function implOf(wrapper: object): Record<string, unknown> {
    const impl = implForWrapper(wrapper);

    if (impl === null) {
        throw new Error('Not a jsdom object: cannot dispatch a trusted event.');
    }

    return impl as Record<string, unknown>;
}

/**
 * Dispatches the event as the user's, inside React's act(); answers whether
 * nothing canceled it.
 */
export function fireTrusted(target: EventTarget, event: Event): boolean {
    const targetImpl = implOf(target);
    const eventImpl = implOf(event);
    const dispatch = targetImpl._dispatch as (
        this: unknown,
        event: unknown,
    ) => boolean;
    let notCanceled = false;
    // The first stop of the dispatch (the window, or a detached tree's root)
    // records what listeners see, so a jsdom that stops honouring the flag
    // fails here rather than in the tests built on this helper.
    const root = target instanceof Node ? target.getRootNode() : target;
    const firstStop =
        root instanceof Document ? (root.defaultView ?? root) : root;
    const seen: { isTrusted?: boolean } = {};
    const watch = (dispatched: Event): void => {
        if (dispatched === event) {
            seen.isTrusted = dispatched.isTrusted;
        }
    };

    eventImpl.isTrusted = true;
    firstStop.addEventListener(event.type, watch, true);
    try {
        act(() => {
            notCanceled = dispatch.call(targetImpl, eventImpl);
        });
    } finally {
        firstStop.removeEventListener(event.type, watch, true);
    }

    if (seen.isTrusted !== true) {
        throw new Error(
            `jsdom did not dispatch the ${event.type} event as trusted: the helper no longer works with this jsdom.`,
        );
    }

    return notCanceled;
}

/** A press of the mouse's main button, then its click: a user's click. */
export function trustedClick(element: Element): void {
    fireTrusted(
        element,
        new MouseEvent('pointerdown', {
            bubbles: true,
            cancelable: true,
            button: 0,
        }),
    );
    fireTrusted(
        element,
        new MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 }),
    );
}

export function trustedKeyDown(element: Element, key: string): void {
    fireTrusted(
        element,
        new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }),
    );
}

/** Focus leaving a field, as React's onBlur hears it. */
export function trustedBlur(element: Element): void {
    fireTrusted(element, new FocusEvent('focusout', { bubbles: true }));
}

/**
 * Runs `handle` inside the dispatch of a trusted click on a detached
 * element, then rethrows what it threw (jsdom would only report it).
 */
export function insideTrustedClick(handle: (event: MouseEvent) => void): void {
    const target = document.createElement('button');
    let failure: { error: unknown } | null = null;

    target.addEventListener('click', (event) => {
        try {
            handle(event);
        } catch (error) {
            failure = { error };
        }
    });
    fireTrusted(target, new MouseEvent('click', { bubbles: true }));

    if (failure !== null) {
        throw (failure as { error: unknown }).error;
    }
}
