import { forwardRef, type ReactNode } from 'react';
import { jsx } from 'react/jsx-runtime';
import { freezeExport } from './freeze';

/** Reads the props React hands a sealed component into the props it draws with. */
export type PropsReader = (props: object) => object;

const { defineProperty, freeze } = Object;

const asGiven: PropsReader = (props) => props;

/**
 * A component as the registry hands it to widget code: a React type a widget
 * renders as a tag and never calls. It is a `forwardRef` type whose render and
 * React marker are not enumerable, so it has no enumerable property at all,
 * and it is frozen, with its render and the component it draws. React renders
 * it like any other type; what the component draws is never handed back to
 * the widget.
 *
 * `readProps` turns the props React passes in into the props the component
 * gets, so a component that forwards whatever it receives can be handed only
 * the ones it is meant to take.
 */
export function sealComponent(
    component: unknown,
    displayName: string,
    readProps: PropsReader = asGiven,
): object {
    freezeExport(component);

    function render(props: object, ref: unknown): ReactNode {
        void ref;

        // `jsx` hands the props object on as it is; `createElement` would
        // copy it through its getters.
        return jsx(component as never, readProps(props));
    }

    render.displayName = displayName;

    const sealed = forwardRef(render) as unknown as Record<string, unknown>;

    // A data property, where React's development build puts a setter.
    defineProperty(sealed, 'displayName', {
        value: displayName,
        enumerable: false,
        writable: false,
    });

    for (const name of ['render', '$$typeof']) {
        defineProperty(sealed, name, { enumerable: false });
    }

    freeze(render);

    return freeze(sealed);
}
