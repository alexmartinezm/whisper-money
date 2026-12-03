import { cn } from '@/lib/utils';
import { type ReactNode, type SyntheticEvent } from 'react';
import { endWidgetGesture } from './gesture';
import { classNameOf } from './props';

/**
 * The `.wm-widget` scope for what a widget draws in a portal (a dialog, a
 * menu, a popover, a select's list). The precompiled widget CSS only applies
 * under `.wm-widget`, and a portal leaves the widget's element for
 * `document.body`; React keeps the rest (the SDK context, the error boundary,
 * the click that opens a gesture) because a portal stays in the widget's tree.
 *
 * The widget's classes go on an inner element: the CSS matches descendants of
 * `.wm-widget`, never the scope itself.
 *
 * A box the widget draws in is contained, as the widget's cell is: it clips
 * what the widget paints (`overflow-hidden`, `contain: paint`) and stacks it
 * on its own (`isolate`, `relative` for its `absolute` children), so nothing
 * of the widget (an `absolute inset-0 z-10` layer, a negative margin, a
 * translate) covers what the SDK draws around it (a dialog's title, badge and
 * close button) or paints outside its box.
 *
 * - `block`: a box of its own, an inline-size container like the widget's
 *   cell, so container variants (`@sm:`) follow the dialog's width. It
 *   reaches 4px past its content (`-m-1 p-1`), so the focus ring of a field
 *   at its edge is not clipped.
 * - `menu`: a contained box that is not a size container, so the menu keeps
 *   the width of its items.
 * - `contents`: no box, for a list whose items must stay the parent's
 *   children for layout (a select's).
 */
export function WidgetScope({
    as = 'block',
    className,
    children,
}: {
    as?: 'block' | 'menu' | 'contents';
    className?: unknown;
    children?: ReactNode;
}) {
    if (as === 'menu') {
        return (
            <div
                data-slot="widget-portal-scope"
                className="wm-widget"
                style={{ display: 'contents' }}
            >
                <div
                    data-slot="widget-portal-box"
                    className="relative isolate overflow-hidden"
                    style={{ contain: 'paint' }}
                >
                    {children}
                </div>
            </div>
        );
    }

    if (as === 'contents') {
        return (
            <div
                data-slot="widget-portal-scope"
                className="wm-widget"
                style={{ display: 'contents' }}
            >
                {children}
            </div>
        );
    }

    return (
        <div
            data-slot="widget-portal-scope"
            className="wm-widget relative isolate -m-1 min-w-0 overflow-hidden p-1"
            style={{ contain: 'paint' }}
        >
            <div className={cn('flex flex-col gap-4', classNameOf(className))}>
                {children}
            </div>
        </div>
    );
}

/**
 * Stops the event in React's tree only: React reads isPropagationStopped()
 * before each handler above, so none of them (the widget's elements around
 * the portal, the dashboard's cell, the page) hears it. `stopPropagation()`
 * would also stop the native event, before the document: Radix waits there
 * for the click that follows a touch to close a menu, popover or select
 * tapped outside of (and for focus leaving one), so a menu opened in a
 * widget's dialog would stay open on a phone, with the page under it locked.
 */
function stopBubblingInReact(event: SyntheticEvent): void {
    event.isPropagationStopped = () => true;
}

/**
 * A click leaving a portal never bubbles back to the widget's frame, which
 * would end its gesture: end it here, once the handlers inside have run.
 */
function endClickInPortal(event: SyntheticEvent): void {
    stopBubblingInReact(event);
    endWidgetGesture();
}

/**
 * Wraps a portal (a dialog, a menu's or a select's list) where the widget
 * placed it. React bubbles events through the component tree, not the page,
 * so without it a click on a menu item would also reach the `onClick` of the
 * row the menu sits in, and closing a dialog would click whatever is around
 * it. The runtime's gesture is opened in the capture phase, before this, and
 * ends here, since the click no longer reaches the frame that would end it.
 * Only portaled content is inside, so it never stops a click on the widget.
 * The page's own native listeners (on the document) still get the event, as
 * they do from any portal of the app; no React handler above it does.
 */
export function PortalBoundary({ children }: { children?: ReactNode }) {
    return (
        <span
            data-slot="widget-portal-boundary"
            style={{ display: 'contents' }}
            onClick={endClickInPortal}
            onDoubleClick={stopBubblingInReact}
            onFocus={stopBubblingInReact}
            onBlur={stopBubblingInReact}
        >
            {children}
        </span>
    );
}
