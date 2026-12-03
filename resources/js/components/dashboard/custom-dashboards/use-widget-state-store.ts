import { update as updateWidgetState } from '@/actions/App/Http/Controllers/Widgets/WidgetStateController';
import { getCsrfToken } from '@/lib/csrf';
import { type UserWidgetDefinition } from '@/types/dashboard';
import { __ } from '@/utils/i18n';
import {
    type WidgetStateHost,
    type WidgetStateValue,
} from '@/widgets/sdk/state';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';

/** A value written on this page, drawn over the one the page loaded with. */
interface LocalValue {
    value: unknown;
    /** Bumped on every write of the key: only the latest one may settle it. */
    write: number;
    /** The server has it, or it was taken back: the next page load may replace it. */
    settled: boolean;
}

type LocalState = Record<string, Record<string, LocalValue>>;

const NO_STATE: WidgetStateHost = { values: {} };

interface StateDeclaration {
    type?: unknown;
    of?: unknown;
}

/**
 * Whether a value written on this page still fits the key's declaration in
 * the widget's current manifest. Every value here is the SDK's plain copy
 * (sdk/state.ts), never the widget's own object.
 */
function fitsDeclaration(value: unknown, declaration: unknown): boolean {
    const { type, of } = (declaration ?? {}) as StateDeclaration;
    const isItem = (item: unknown) => typeof item === of;

    if (type === 'array') {
        return Array.isArray(value) && value.every(isItem);
    }

    if (type === 'record') {
        return (
            typeof value === 'object' &&
            value !== null &&
            !Array.isArray(value) &&
            Object.values(value).every(isItem)
        );
    }

    return typeof type === 'string' && typeof value === type;
}

/**
 * One key to the server. `widgetId` is the host's own (the page's widget
 * definitions), never something the widget chose, and `value` is the SDK's
 * plain copy of what the widget asked for (sdk/state.ts): the request is
 * built from nothing the widget holds.
 */
async function save(widgetId: string, key: string, value: WidgetStateValue) {
    const response = await fetch(updateWidgetState.url(widgetId), {
        method: 'PATCH',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': getCsrfToken(),
        },
        body: JSON.stringify({ key, value }),
    });

    if (!response.ok) {
        const body = (await response.json().catch(() => null)) as {
            message?: string;
        } | null;

        // For whoever debugs the widget: why its value was refused.
        console.warn(
            `useWidgetState('${key}') was not saved: ${body?.message ?? response.status}`,
        );

        throw new Error('The widget state was not saved.');
    }
}

/**
 * The state of the user widgets on the dashboard, one per widget however
 * many times it is placed: what the page loaded with, under the values
 * written since. A write is drawn at once and saved in the background, one
 * request at a time per key so the last write is the one kept; a refused
 * save takes the value back and says so in a toast. With `canWrite` off
 * (the dashboard is edited, the demo account) the widgets only read it.
 */
export function useWidgetStateStore(
    definitions: Record<string, UserWidgetDefinition> | undefined,
    canWrite: boolean,
): (widgetId: string) => WidgetStateHost {
    const [local, setLocal] = useState<LocalState>({});
    const latest = useRef<LocalState>({});
    const queues = useRef(new Map<string, Promise<unknown>>());
    /** The last value the server took for each key since the page loaded. */
    const confirmed = useRef(new Map<string, unknown>());
    const writes = useRef(0);

    const commit = useCallback((next: (previous: LocalState) => LocalState) => {
        latest.current = next(latest.current);
        setLocal(latest.current);
    }, []);

    // A new page load has the saved values: drop the ones it now holds.
    useEffect(() => {
        confirmed.current.clear();
        commit((previous) =>
            Object.fromEntries(
                Object.entries(previous).map(([id, values]) => [
                    id,
                    Object.fromEntries(
                        Object.entries(values).filter(
                            ([, entry]) => !entry.settled,
                        ),
                    ),
                ]),
            ),
        );
    }, [definitions, commit]);

    // A write still in flight when the manifest changed may be for a key it
    // no longer declares, or of the type it had: only a local value that
    // fits a key the current manifest declares is drawn over the loaded one.
    const valuesOf = useCallback(
        (widgetId: string, from: LocalState): Record<string, unknown> => {
            const definition = definitions?.[widgetId];
            const loaded: Record<string, unknown> = definition?.state ?? {};
            const declarations = (definition?.manifest.state ?? {}) as Record<
                string,
                unknown
            >;

            return {
                ...loaded,
                ...Object.fromEntries(
                    Object.entries(from[widgetId] ?? {}).flatMap(
                        ([key, entry]) =>
                            Object.hasOwn(loaded, key) &&
                            Object.hasOwn(declarations, key) &&
                            fitsDeclaration(entry.value, declarations[key])
                                ? [[key, entry.value]]
                                : [],
                    ),
                ),
            };
        },
        [definitions],
    );

    const set = useCallback(
        (widgetId: string, key: string, entry: LocalValue) =>
            commit((previous) => ({
                ...previous,
                [widgetId]: { ...previous[widgetId], [key]: entry },
            })),
        [commit],
    );

    const forget = useCallback(
        (widgetId: string, key: string) =>
            commit((previous) => {
                const values = { ...previous[widgetId] };
                delete values[key];

                return { ...previous, [widgetId]: values };
            }),
        [commit],
    );

    const write = useCallback(
        (
            widgetId: string,
            key: string,
            next: (previous: unknown) => WidgetStateValue | undefined,
        ): boolean => {
            const value = next(valuesOf(widgetId, latest.current)[key]);

            // The SDK refused the widget's value, and said why.
            if (value === undefined) {
                return false;
            }

            const id = ++writes.current;
            const isLatest = () =>
                latest.current[widgetId]?.[key]?.write === id;
            set(widgetId, key, { value, write: id, settled: false });

            const queueKey = `${widgetId}:${key}`;
            const sent = (queues.current.get(queueKey) ?? Promise.resolve())
                .catch(() => undefined)
                .then(() => save(widgetId, key, value))
                .then(
                    () => {
                        confirmed.current.set(queueKey, value);
                        if (isLatest()) {
                            set(widgetId, key, {
                                value,
                                write: id,
                                settled: true,
                            });
                        }
                    },
                    () => {
                        // Back to what the server holds: the last write it
                        // took, else what the page loaded with.
                        if (isLatest()) {
                            if (confirmed.current.has(queueKey)) {
                                set(widgetId, key, {
                                    value: confirmed.current.get(queueKey),
                                    write: id,
                                    settled: true,
                                });
                            } else {
                                forget(widgetId, key);
                            }
                        }
                        toast.error(
                            __('The widget could not save that change.'),
                        );
                    },
                );
            queues.current.set(queueKey, sent);

            return true;
        },
        [valuesOf, set, forget],
    );

    // One host per widget, rebuilt when what it draws or may do changes.
    const hosts = useMemo(
        () =>
            Object.fromEntries(
                Object.keys(definitions ?? {}).map((widgetId) => [
                    widgetId,
                    {
                        values: valuesOf(widgetId, local),
                        write: canWrite
                            ? (key, next) => write(widgetId, key, next)
                            : undefined,
                    } satisfies WidgetStateHost,
                ]),
            ),
        [definitions, valuesOf, local, canWrite, write],
    );

    return useCallback(
        (widgetId: string) => hosts[widgetId] ?? NO_STATE,
        [hosts],
    );
}
