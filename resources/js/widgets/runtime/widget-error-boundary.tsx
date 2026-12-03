import { __ } from '@/utils/i18n';
import { TriangleAlert } from 'lucide-react';
import { Component, type ErrorInfo, type ReactNode } from 'react';
import { ownDataValue, primitiveText } from '../sdk/widget-input';

/** A user widget's failure, as the runtime reports it to be kept with it. */
export interface WidgetRuntimeError {
    /** `load`: the module did not load; `render`: the component threw. */
    phase: 'load' | 'render';
    message: string;
    stack: string | null;
    componentStack: string | null;
}

/** Taken when the module loads, before any widget runs. */
const {
    getOwnPropertyDescriptor: describeOwn,
    getPrototypeOf,
    hasOwn,
} = Object;
const { apply } = Reflect;
const ERROR_PROTOTYPE = Error.prototype;

/**
 * The engine's own error prototypes. The engine writes the stack of an error
 * from its `name` and `message` the first time it is read; it is read
 * through the engine's getter only for an error whose prototype is one of
 * these (no class of the widget's), and whose `name` and `message` are text
 * held as data wherever they are found.
 */
const ENGINE_ERROR_PROTOTYPES: readonly object[] = [
    ERROR_PROTOTYPE,
    TypeError.prototype,
    RangeError.prototype,
    ReferenceError.prototype,
    SyntaxError.prototype,
    EvalError.prototype,
    URIError.prototype,
];

/**
 * The engine's own getters of `stack`: V8 puts one on each error, Firefox one
 * on the prototype. Only these run; a getter a widget defined never does.
 */
const ENGINE_STACK_GETTERS: readonly unknown[] = [
    describeOwn(new Error(), 'stack')?.get,
    describeOwn(ERROR_PROTOTYPE, 'stack')?.get,
].filter((getter) => typeof getter === 'function');

/** How far up its prototypes an error is looked for. */
const MAX_ERROR_PROTOTYPES = 8;

/** What a widget throws that is neither an error nor a primitive reports this. */
export const NOT_AN_ERROR_MESSAGE =
    'The widget threw a value that is not an Error.';

/**
 * What a widget threw, as text the app keeps. The thrown value may be the
 * widget's own, so it is read without calling anything on it or running a
 * getter (see sdk/widget-input.ts): an error's `message` and `stack` as its
 * own data properties (the stack through the engine's own getter only when
 * nothing of the widget's runs while the engine writes it, see stackOf), a
 * primitive as its text, and anything else as a fixed message.
 */
export function toWidgetRuntimeError(
    phase: WidgetRuntimeError['phase'],
    error: unknown,
    componentStack: string | null = null,
): WidgetRuntimeError {
    const isError = isAnError(error);
    let message = primitiveText(error) || NOT_AN_ERROR_MESSAGE;

    if (isError) {
        const own = ownDataValue(error, 'message');

        message = typeof own === 'string' ? own : '';
    }

    return {
        phase,
        message: message.slice(0, 2000),
        stack: isError ? stackOf(error) : null,
        componentStack:
            typeof componentStack === 'string'
                ? componentStack.slice(0, 8000)
                : null,
    };
}

/** Whether `Error.prototype` is among the value's prototypes. */
function isAnError(value: unknown): value is object {
    if (typeof value !== 'object' || value === null) {
        return false;
    }

    let prototype: unknown = getPrototypeOf(value);

    for (
        let level = 0;
        level < MAX_ERROR_PROTOTYPES && prototype !== null;
        level++
    ) {
        if (prototype === ERROR_PROTOTYPE) {
            return true;
        }

        prototype = getPrototypeOf(prototype);
    }

    return false;
}

/**
 * The stack as an own data property, or through the engine's own getter
 * (on the error, or inherited from Error.prototype when it has none) when
 * engineWritesOnlyText allows it; otherwise none.
 */
function stackOf(error: object): string | null {
    const descriptor = describeOwn(error, 'stack');
    let stack: unknown = null;

    if (descriptor !== undefined && hasOwn(descriptor, 'value')) {
        stack = descriptor.value;
    } else if (engineWritesOnlyText(error)) {
        const getter =
            descriptor === undefined
                ? describeOwn(ERROR_PROTOTYPE, 'stack')?.get
                : descriptor.get;

        if (ENGINE_STACK_GETTERS.includes(getter)) {
            try {
                stack = apply(getter as () => unknown, error, []);
            } catch {
                stack = null;
            }
        }
    }

    return typeof stack === 'string' ? stack.slice(0, 8000) : null;
}

/**
 * Whether the engine can write the error's stack without running anything:
 * its prototype is one of the engine's own error prototypes, and its `name`
 * and `message` are text held as data where the engine finds them (on the
 * error, on that prototype or on Error.prototype).
 */
function engineWritesOnlyText(error: object): boolean {
    const prototype: unknown = getPrototypeOf(error);

    if (!ENGINE_ERROR_PROTOTYPES.includes(prototype as object)) {
        return false;
    }

    const holders = [error, prototype as object, ERROR_PROTOTYPE];

    return isTextOn(holders, 'name') && isTextOn(holders, 'message');
}

/** Whether the first of `holders` that has `key` holds text there as data. */
function isTextOn(holders: readonly object[], key: string): boolean {
    for (let index = 0; index < holders.length; index++) {
        const descriptor = describeOwn(holders[index], key);

        if (descriptor !== undefined) {
            return (
                hasOwn(descriptor, 'value') &&
                typeof descriptor.value === 'string'
            );
        }
    }

    return false;
}

/** The cell of a widget that failed: the dashboard around it keeps working. */
export function WidgetErrorState({
    message,
    title = __('This widget stopped working'),
    hint = __('Ask your agent to fix it, or remove it from the dashboard.'),
}: {
    message: string;
    title?: string;
    hint?: string;
}) {
    return (
        <div
            role="alert"
            data-slot="user-widget-error"
            className="flex h-full flex-col items-center justify-center gap-2 rounded-xl border border-dashed border-destructive/40 p-4 text-center"
        >
            <TriangleAlert className="size-5 text-destructive" />
            <p className="text-sm font-medium">{title}</p>
            <p className="text-xs text-muted-foreground">{hint}</p>
            <p
                title={message}
                className="line-clamp-2 max-w-full font-mono text-xs break-words text-muted-foreground"
            >
                {message}
            </p>
        </div>
    );
}

interface Props {
    /** The boundary tries again when this changes (new data can fix it). */
    resetKey: unknown;
    onError: (error: WidgetRuntimeError) => void;
    children: ReactNode;
}

interface State {
    error: WidgetRuntimeError | null;
}

/**
 * Catches what a user widget throws while rendering, so one broken widget
 * shows an error in its own cell instead of taking the dashboard down, and
 * hands the error to `onError` to be stored with the widget for its agent.
 */
export class WidgetErrorBoundary extends Component<Props, State> {
    override state: State = { error: null };

    static getDerivedStateFromError(error: unknown): State {
        return { error: toWidgetRuntimeError('render', error) };
    }

    override componentDidCatch(error: unknown, info: ErrorInfo): void {
        this.props.onError(
            toWidgetRuntimeError('render', error, info.componentStack ?? null),
        );
    }

    override componentDidUpdate(previous: Props): void {
        if (this.state.error && previous.resetKey !== this.props.resetKey) {
            this.setState({ error: null });
        }
    }

    override render(): ReactNode {
        if (this.state.error) {
            return <WidgetErrorState message={this.state.error.message} />;
        }

        return this.props.children;
    }
}
