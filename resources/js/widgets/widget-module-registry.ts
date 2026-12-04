import { createChartBoundary } from './chart-boundary';
import type { WidgetModuleRegistry } from './load-widget-module';
import { deepFreeze, freezeExport } from './runtime/freeze';
import { sealComponent } from './runtime/seal-component';
import { classNameOf, stringOf } from './sdk/props';
import { ownDataValue, REFUSED } from './sdk/widget-input';
import { REACT_EXPORTS, SDK_MODULE } from './validator/allowlist';
import { isLucideIcon, LUCIDE_ICON_PROPS } from './validator/component-props';
import { SDK_COMPONENTS } from './validator/sdk-spec';
import { createWidgetJsxRuntime } from './widget-jsx-runtime';

const { entries, fromEntries, hasOwn, keys } = Object;

/**
 * The module instances user widgets run against, ready for
 * `registerWidgetModules()`. Recharts and lucide are imported here, lazily, so
 * only pages that render user widgets pay for the whole of them (a widget may
 * use any icon). Every module is cut down to what the validator lets widgets
 * import, so a module that slipped past it still cannot link `createElement`,
 * `Customized` or lucide's raw `Icon`. Every Recharts component is handed
 * out behind its chart boundary (chart-boundary.ts), which passes Recharts
 * only the props the validator lists, read and copied at runtime.
 *
 * Every component is handed out sealed (runtime/seal-component.ts): a widget
 * renders it as a tag, and the type an element of it carries is not a
 * function the widget can call. An icon reads only the icon props.
 *
 * The SDK is passed in: it is built in T8 on top of this.
 */
export async function createWidgetModuleRegistry(
    sdk: Readonly<Record<string, unknown>>,
): Promise<WidgetModuleRegistry> {
    const [react, jsxRuntime, recharts, lucide] = await Promise.all([
        import('react'),
        import('react/jsx-runtime'),
        import('recharts'),
        import('@/lib/lucide-icons'),
    ]);

    return {
        react: pick(react, REACT_EXPORTS),
        'react/jsx-runtime': createWidgetJsxRuntime(
            jsxRuntime as Parameters<typeof createWidgetJsxRuntime>[0],
        ),
        recharts: createChartBoundary(recharts),
        'lucide-react': sealedIcons(lucide),
        [SDK_MODULE]: sealedSdk(sdk),
    };
}

/** The SDK, its components sealed and its values as they are. */
function sealedSdk(
    sdk: Readonly<Record<string, unknown>>,
): Readonly<Record<string, unknown>> {
    return fromEntries(
        entries(sdk).map(([name, value]) => [
            name,
            hasOwn(SDK_COMPONENTS, name) ? sealComponent(value, name) : value,
        ]),
    );
}

/**
 * Every lucide icon, each sealed once (its aliases share it) and reading only
 * the icon props. lucide's own `Icon`, which every icon draws through, and
 * each icon's node data are frozen too: they are the app's as well.
 */
function sealedIcons(
    lucide: Readonly<Record<string, unknown>>,
): Readonly<Record<string, unknown>> {
    const sealed = new Map<unknown, object>();
    const icons: Record<string, unknown> = {};

    for (const [name, value] of entries(lucide)) {
        if (!isLucideIcon(name, value)) {
            continue;
        }

        let icon = sealed.get(value);

        if (icon === undefined) {
            freezeIconInternals(value);
            icon = sealComponent(
                value,
                (value as { displayName?: string }).displayName ?? name,
                readIconProps,
            );
            sealed.set(value, icon);
        }

        icons[name] = icon;
    }

    return icons;
}

/** The base `Icon` an icon draws through, and the node data it hands it. */
function freezeIconInternals(icon: unknown): void {
    const render = (icon as { render?: unknown }).render;

    if (typeof render !== 'function') {
        return;
    }

    const drawn = render({}, null) as { type?: unknown; props?: unknown };

    freezeExport(drawn.type);
    deepFreeze((drawn.props as { icon?: unknown } | undefined)?.icon);
}

const ARIA_NAME = /^aria-[a-z]+$/;

/**
 * The props an icon draws with: only the icon props and `aria-*`, each an
 * own data value of the type it takes, and the children.
 */
function readIconProps(props: object): object {
    const read: Record<string, unknown> = {};

    for (const name of keys(props)) {
        const value = ownDataValue(props, name);
        const kept = value === REFUSED ? undefined : readIconProp(name, value);

        if (kept !== undefined) {
            read[name] = kept;
        }
    }

    return read;
}

function readIconProp(name: string, value: unknown): unknown {
    if (name === 'children') {
        return value;
    }

    if (name === 'className') {
        return classNameOf(value);
    }

    if (name === 'title') {
        return stringOf(value);
    }

    const isIconProp =
        (name !== 'key' && hasOwn(LUCIDE_ICON_PROPS, name)) ||
        ARIA_NAME.test(name);

    return isIconProp ? primitiveOf(value) : undefined;
}

/** A string, a finite number or a boolean, as given. */
function primitiveOf(value: unknown): unknown {
    return typeof value === 'string' ||
        typeof value === 'boolean' ||
        (typeof value === 'number' && Number.isFinite(value))
        ? value
        : undefined;
}

function pick(
    module: object,
    names: ReadonlySet<string>,
): Readonly<Record<string, unknown>> {
    return Object.fromEntries(
        Object.entries(module).filter(([name]) => names.has(name)),
    );
}
