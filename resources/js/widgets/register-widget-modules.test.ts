import { describe, expect, it, vi } from 'vitest';
import { registerWidgetModules } from './load-widget-module';
import { widgetSdkModule } from './runtime/widget-runtime';
import * as sdk from './sdk';
import { SDK_MODULE } from './validator/allowlist';
import { createWidgetJsxRuntime, type JsxRuntime } from './widget-jsx-runtime';

/** What each export looked like when the intrinsics were hardened. */
const hardening = vi.hoisted(() => ({
    calls: 0,
    frozenAtHardening: [] as boolean[],
    exports: [] as unknown[],
}));

vi.mock('./runtime/harden-intrinsics', () => ({
    hardenIntrinsics: () => {
        hardening.calls++;
        hardening.frozenAtHardening = hardening.exports.map((value) =>
            Object.isFrozen(value),
        );
    },
}));

/** The SDK's interactive primitives (upstream #1483), components and all. */
const INTERACTIVE_EXPORTS = [
    'Dialog',
    'Input',
    'Label',
    'Switch',
    'Select',
    'SelectItem',
    'Tabs',
    'TabsContent',
    'DropdownMenu',
    'DropdownMenuTrigger',
    'DropdownMenuContent',
    'DropdownMenuItem',
    'DropdownMenuLabel',
    'DropdownMenuSeparator',
    'Popover',
    'PopoverTrigger',
    'PopoverContent',
] as const;

describe('registerWidgetModules with the interactive primitives', () => {
    it('hardens the intrinsics first, then freezes every new export', () => {
        const module = widgetSdkModule(sdk);
        const exported = INTERACTIVE_EXPORTS.map((name) => module[name]);

        hardening.exports = exported;

        expect(exported.every((value) => typeof value === 'function')).toBe(
            true,
        );

        registerWidgetModules({
            [SDK_MODULE]: module,
        } as unknown as Parameters<typeof registerWidgetModules>[0]);

        expect(hardening.calls).toBe(1);
        // Nothing of the SDK was frozen yet when the intrinsics were hardened.
        expect(hardening.frozenAtHardening).toEqual(exported.map(() => false));

        const registry = (globalThis as unknown as Record<symbol, unknown>)[
            Symbol.for('whisper-money.widget-modules')
        ] as Record<string, Record<string, unknown>>;
        const registered = registry[SDK_MODULE];

        for (const name of INTERACTIVE_EXPORTS) {
            expect(registered[name], name).toBe(sdk[name]);
            expect(Object.isFrozen(registered[name]), name).toBe(true);
        }

        expect(() => {
            (sdk.Dialog as unknown as { displayName: string }).displayName =
                'Evil';
        }).toThrow(TypeError);
    });

    it('hands the new components frozen element props', () => {
        const jsx = vi.fn(
            (type: unknown, props: Record<string, unknown>, key?: unknown) => ({
                $$typeof: Symbol.for('react.transitional.element'),
                type,
                key,
                props,
            }),
        );
        const runtime = createWidgetJsxRuntime({
            jsx,
            jsxs: jsx,
            Fragment: Symbol.for('react.fragment'),
        } as unknown as JsxRuntime);
        const tabs = [{ value: 'a', label: 'A' }];
        const element = runtime.jsx(sdk.Tabs, {
            tabs,
            onValueChange: () => {},
        }) as { props: { tabs: { value: string }[] } };

        expect(Object.isFrozen(element)).toBe(true);
        expect(Object.isFrozen(element.props)).toBe(true);
        expect(Object.isFrozen(element.props.tabs)).toBe(true);
        expect(Object.isFrozen(element.props.tabs[0])).toBe(true);
    });
});
