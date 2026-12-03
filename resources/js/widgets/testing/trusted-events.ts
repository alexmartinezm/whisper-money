import { act } from '@testing-library/react';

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

/** jsdom's implementation object behind a DOM wrapper. */
function implOf(wrapper: object): Record<string, unknown> {
    const impl = Object.getOwnPropertySymbols(wrapper)
        .filter((symbol) => symbol.description === 'impl')
        .map((symbol) => (wrapper as Record<symbol, unknown>)[symbol])
        .find((value) => typeof value === 'object' && value !== null);

    if (impl === undefined) {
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

    eventImpl.isTrusted = true;
    act(() => {
        notCanceled = dispatch.call(targetImpl, eventImpl);
    });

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
