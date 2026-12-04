import { createChartBoundary } from './chart-boundary';
import type { WidgetModuleRegistry } from './load-widget-module';
import { REACT_EXPORTS, SDK_MODULE } from './validator/allowlist';
import { isLucideIcon } from './validator/component-props';
import { createWidgetJsxRuntime } from './widget-jsx-runtime';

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
        'lucide-react': Object.fromEntries(
            Object.entries(lucide).filter(([name, value]) =>
                isLucideIcon(name, value),
            ),
        ),
        [SDK_MODULE]: sdk,
    };
}

function pick(
    module: object,
    names: ReadonlySet<string>,
): Readonly<Record<string, unknown>> {
    return Object.fromEntries(
        Object.entries(module).filter(([name]) => names.has(name)),
    );
}
