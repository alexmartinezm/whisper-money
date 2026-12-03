import { type UserWidgetDefinition } from '@/types/dashboard';
import { WidgetSdkProvider, type WidgetSdkValue } from '@/widgets/sdk/context';
import { useLazyWidgetData } from '@/widgets/sdk/lazy-data';
import { act, render, renderHook, waitFor } from '@testing-library/react';
import { createElement, type ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    MAX_CONCURRENT_LOADS,
    MAX_PARAM_SETS,
    MAX_RETRY_AFTER_MS,
    useLazyWidgetDataStore,
} from './use-lazy-widget-data-store';

/** Only what the store reads: the widget and its revision. */
function definition(id: string, revision = 1): UserWidgetDefinition {
    return { id, revision } as UserWidgetDefinition;
}

function answering(
    status: number,
    body: unknown,
    headers: Record<string, string> = {},
) {
    return {
        ok: status < 400,
        status,
        headers: new Headers(headers),
        json: () => Promise.resolve(body),
    };
}

/** The route's answer for one lazy call of the widget's revision. */
function lazyAnswer(status: number, body: unknown, revision = 1) {
    return answering(200, { revision, key: 'year', status, body });
}

describe('useLazyWidgetDataStore', () => {
    const fetchMock = vi.fn();

    beforeEach(() => {
        fetchMock
            .mockReset()
            .mockResolvedValue(lazyAnswer(200, { data: ['row'] }));
        vi.stubGlobal('fetch', fetchMock);
        vi.useFakeTimers({ toFake: ['Date'] });
        vi.setSystemTime(new Date('2026-12-03T10:00:00Z'));
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    /** Moves the page's clock on, as the backoff reads it. */
    function wait(ms: number) {
        vi.setSystemTime(Date.now() + ms);
    }

    type Options = {
        range?: { from: string; to: string };
        refreshToken?: number;
    };

    function hostFor(
        widgets: Record<string, UserWidgetDefinition>,
        id = 'a',
        options: Options = {},
    ) {
        const { result, rerender } = renderHook(
            ({ widgets, options }) => useLazyWidgetDataStore(widgets, options),
            { initialProps: { widgets, options } },
        );

        return {
            host: () => result.current(id),
            rerender: (
                next: Record<string, UserWidgetDefinition>,
                nextOptions: Options = options,
            ) => rerender({ widgets: next, options: nextOptions }),
        };
    }

    it('reads the call through the gateway, with the params as JSON', async () => {
        const { host } = hostFor({ a: definition('a') });

        await expect(
            host().load('year', { from: '2025-12-01' }),
        ).resolves.toEqual({ data: ['row'] });

        const url = new URL(fetchMock.mock.calls[0][0], 'http://x');
        expect(url.pathname).toBe('/widgets/a/data/year');
        expect(JSON.parse(url.searchParams.get('params')!)).toEqual({
            from: '2025-12-01',
        });
    });

    it('sends no params when there are none', async () => {
        const { host } = hostFor({ a: definition('a') });

        await host().load('year', {});

        expect(fetchMock.mock.calls[0][0]).toBe('/widgets/a/data/year');
    });

    it('reads the same call with the same params once for the page', async () => {
        const { host } = hostFor({ a: definition('a') });

        await Promise.all([
            host().load('year', { from: 'a', to: 'b' }),
            host().load('year', { to: 'b', from: 'a' }),
        ]);
        await host().load('year', { from: 'a', to: 'b' });
        await host().load('year', { from: 'c', to: 'b' });

        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it('reads anew for a new revision of the widget', async () => {
        const { host, rerender } = hostFor({ a: definition('a') });

        await host().load('year', {});
        rerender({ a: definition('a', 2) });
        fetchMock.mockResolvedValueOnce(lazyAnswer(200, { data: ['v2'] }, 2));

        await expect(host().load('year', {})).resolves.toEqual({
            data: ['v2'],
        });
        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it("never hands over an answer read for another revision than the page's", async () => {
        // update_widget landed while the load was on its way.
        fetchMock.mockResolvedValue(lazyAnswer(200, { data: ['v2'] }, 2));
        const { host } = hostFor({ a: definition('a') });

        await expect(host().load('year', {})).rejects.toThrow(
            'The widget changed while its data loaded',
        );
        // A stale answer is a failure like any other: no retry loop.
        await expect(host().load('year', {})).rejects.toThrow(
            'The widget changed while its data loaded',
        );
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it("fails with the API's message when the call is refused, and keeps that failure until a user action or its backoff", async () => {
        fetchMock.mockResolvedValueOnce(
            lazyAnswer(422, { message: 'The from field must be a date.' }),
        );
        const { host } = hostFor({ a: definition('a') });

        await expect(host().load('year', { from: 'x' })).rejects.toThrow(
            'The from field must be a date.',
        );
        await expect(host().load('year', { from: 'x' })).rejects.toThrow(
            'The from field must be a date.',
        );
        wait(9_000);
        await expect(host().load('year', { from: 'x' })).rejects.toThrow(
            'The from field must be a date.',
        );
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // A user action asks again at once.
        await expect(host().load('year', { from: 'x' }, true)).resolves.toEqual(
            { data: ['row'] },
        );
        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it('waits longer after each failure in a row: 10 s, 30 s, then a minute', async () => {
        fetchMock.mockResolvedValue(lazyAnswer(500, { message: 'down' }));
        const { host } = hostFor({ a: definition('a') });
        const attempt = () =>
            host()
                .load('year', {})
                .catch(() => undefined);

        await attempt();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        for (const delay of [10_000, 30_000, 60_000, 60_000]) {
            const before = fetchMock.mock.calls.length;
            wait(delay - 1);
            await attempt();
            expect(fetchMock).toHaveBeenCalledTimes(before);
            wait(1);
            await attempt();
            expect(fetchMock).toHaveBeenCalledTimes(before + 1);
        }
    });

    it('backs off a 429 for its Retry-After, every load of the page and a user action included', async () => {
        fetchMock.mockResolvedValueOnce(
            answering(
                429,
                { message: 'Too Many Attempts.' },
                { 'Retry-After': '45' },
            ),
        );
        const { result } = renderHook(() =>
            useLazyWidgetDataStore({ a: definition('a'), b: definition('b') }),
        );
        const host = (id: string) => result.current(id);

        await expect(host('a').load('year', {})).rejects.toThrow(
            'Too Many Attempts.',
        );
        wait(44_000);
        await expect(host('a').load('year', {}, true)).rejects.toThrow(
            'Too many lazy loads',
        );
        await expect(host('b').load('year', { n: 1 })).rejects.toThrow(
            'Too many lazy loads',
        );
        expect(fetchMock).toHaveBeenCalledTimes(1);

        wait(1_000);
        await expect(host('a').load('year', {})).resolves.toEqual({
            data: ['row'],
        });
        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it("backs off the gateway's own 429 for the page too", async () => {
        fetchMock.mockResolvedValueOnce(
            lazyAnswer(429, { message: 'Too Many Attempts.' }),
        );
        const { host } = hostFor({ a: definition('a') });

        await expect(host().load('year', {})).rejects.toThrow(
            'Too Many Attempts.',
        );
        await expect(host().load('year', { n: 1 }, true)).rejects.toThrow(
            'Too many lazy loads',
        );
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it(`holds a 429 back at most ${MAX_RETRY_AFTER_MS / 1000} s, and at least the first backoff`, async () => {
        fetchMock
            .mockResolvedValueOnce(
                answering(429, {}, { 'Retry-After': '86400' }),
            )
            .mockResolvedValueOnce(answering(429, {}, { 'Retry-After': '0' }));
        const { host } = hostFor({ a: definition('a') });

        await expect(host().load('year', {})).rejects.toThrow('HTTP 429');
        wait(MAX_RETRY_AFTER_MS - 1);
        await expect(host().load('year', {})).rejects.toThrow(
            'Too many lazy loads',
        );
        wait(1);
        await expect(host().load('year', {})).rejects.toThrow('HTTP 429');
        expect(fetchMock).toHaveBeenCalledTimes(2);

        // Retry-After: 0 still waits the second failure's backoff.
        wait(29_999);
        await expect(host().load('year', {}, true)).rejects.toThrow(
            'Too many lazy loads',
        );
        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it('drops what an older generation read: back on the same range, it reads again', async () => {
        const widgets = { a: definition('a') };
        const october = { from: '2026-10-01', to: '2026-10-31' };
        const { host, rerender } = hostFor(widgets, 'a', { range: october });

        await host().load('year', {});
        rerender(widgets, {
            range: { from: '2026-11-01', to: '2026-11-30' },
        });
        await host().load('year', {});
        rerender(widgets, { range: october });
        await host().load('year', {});

        expect(fetchMock).toHaveBeenCalledTimes(3);
    });

    it('drops what a widget read once it leaves the page', async () => {
        const { host, rerender } = hostFor({ a: definition('a') });

        await host().load('year', {});
        rerender({});
        rerender({ a: definition('a') });
        await host().load('year', {});

        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it("fails with the server's message when it refuses the params", async () => {
        fetchMock.mockResolvedValueOnce(
            answering(422, {
                message: 'GET /transactions has no parameter "endpoint".',
            }),
        );
        const { host } = hostFor({ a: definition('a') });

        await expect(
            host().load('year', { endpoint: 'GET /spaces' }),
        ).rejects.toThrow('GET /transactions has no parameter "endpoint".');
    });

    it("reads for the dashboard's range, and anew when it changes or the data refreshes", async () => {
        const widgets = { a: definition('a') };
        const range = { from: '2026-10-01', to: '2026-10-31' };
        const { host, rerender } = hostFor(widgets, 'a', { range });

        await host().load('year', {});
        await host().load('year', {});
        rerender(widgets, { range: { from: '2026-11-01', to: '2026-11-30' } });
        await host().load('year', {});
        rerender(widgets, {
            range: { from: '2026-11-01', to: '2026-11-30' },
            refreshToken: 1,
        });
        await host().load('year', {});

        expect(fetchMock).toHaveBeenCalledTimes(3);
        const url = new URL(fetchMock.mock.calls[0][0], 'http://x');
        expect(url.searchParams.get('range[from]')).toBe('2026-10-01');
        expect(url.searchParams.get('range[to]')).toBe('2026-10-31');
    });

    it('fails for a widget that is not on the page', async () => {
        const { host } = hostFor({ a: definition('a') }, 'b');

        await expect(host().load('year', {})).rejects.toThrow();
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('hands the answer over frozen', async () => {
        const { host } = hostFor({ a: definition('a') });

        const answer = (await host().load('year', {})) as { data: string[] };

        expect(Object.isFrozen(answer)).toBe(true);
        expect(Object.isFrozen(answer.data)).toBe(true);
    });

    it(`loads at most ${MAX_CONCURRENT_LOADS} calls of one widget at once`, async () => {
        fetchMock.mockReset().mockImplementation(() => new Promise(() => {}));
        const { result } = renderHook(() =>
            useLazyWidgetDataStore({ a: definition('a'), b: definition('b') }),
        );
        const loads = Array.from({ length: MAX_CONCURRENT_LOADS + 2 }, (_, n) =>
            result.current('a').load('year', { n }),
        );
        loads.forEach((load) => load.catch(() => undefined));

        await expect(loads[MAX_CONCURRENT_LOADS]).rejects.toThrow(
            'already loading',
        );
        expect(fetchMock).toHaveBeenCalledTimes(MAX_CONCURRENT_LOADS);

        // Another widget has its own.
        void result.current('b').load('year', {});
        expect(fetchMock).toHaveBeenCalledTimes(MAX_CONCURRENT_LOADS + 1);
    });

    it(`reads at most ${MAX_PARAM_SETS} different loads of one widget until the data is read anew`, async () => {
        const widgets = { a: definition('a') };
        const { host, rerender } = hostFor(widgets);

        for (let n = 0; n < MAX_PARAM_SETS; n++) {
            await host().load('year', { n });
        }

        await expect(
            host().load('year', { n: MAX_PARAM_SETS }),
        ).rejects.toThrow(`already loaded ${MAX_PARAM_SETS} different`);
        // What it already read is still answered.
        await expect(host().load('year', { n: 0 })).resolves.toEqual({
            data: ['row'],
        });
        expect(fetchMock).toHaveBeenCalledTimes(MAX_PARAM_SETS);

        rerender(widgets, { refreshToken: 1 });
        await host().load('year', { n: MAX_PARAM_SETS });
        expect(fetchMock).toHaveBeenCalledTimes(MAX_PARAM_SETS + 1);
    });

    it(`counts the loads that failed toward the ${MAX_PARAM_SETS} different ones`, async () => {
        fetchMock.mockResolvedValue(lazyAnswer(422, { message: 'nope' }));
        const { host } = hostFor({ a: definition('a') });

        for (let n = 0; n < MAX_PARAM_SETS; n++) {
            await expect(host().load('year', { n })).rejects.toThrow('nope');
        }

        // Neither new params nor the end of every backoff dodge the cap.
        wait(60_000);
        await expect(
            host().load('year', { n: MAX_PARAM_SETS }, true),
        ).rejects.toThrow(`already loaded ${MAX_PARAM_SETS} different`);
        expect(fetchMock).toHaveBeenCalledTimes(MAX_PARAM_SETS);
    });

    describe('a widget that calls load() while it renders', () => {
        /**
         * The dashboard's store and SDK around a widget body. The dashboard
         * is on the page before the widget draws, as on the real page: its
         * store outlives a widget that fails.
         */
        /** Lets every answer on its way land. */
        const settled = () =>
            act(() => new Promise((resolve) => setTimeout(resolve, 20)));

        function drawWidget(body: () => ReactNode) {
            function Widget() {
                return body();
            }

            function Dashboard({ withWidget }: { withWidget: boolean }) {
                const lazyDataFor = useLazyWidgetDataStore({
                    a: definition('a'),
                });
                const sdk = {
                    data: {},
                    accounts: {},
                    categories: [],
                    labels: [],
                    state: { values: {} },
                    lazyData: lazyDataFor('a'),
                    env: {
                        theme: 'light',
                        width: '1/2',
                        height: 'm',
                        isCompact: false,
                        privacyMode: false,
                        currency: 'EUR',
                        locale: 'en-US',
                    },
                } satisfies WidgetSdkValue;

                return createElement(WidgetSdkProvider, {
                    value: sdk,
                    children: withWidget ? createElement(Widget) : null,
                });
            }

            const { rerender } = render(
                createElement(Dashboard, { withWidget: false }),
            );
            const redraw = () =>
                rerender(createElement(Dashboard, { withWidget: true }));
            redraw();

            return { redraw };
        }

        it('asks once for the same params, however often it renders', async () => {
            const { redraw } = drawWidget(() => {
                const year = useLazyWidgetData('year');
                year.load({ from: '2026-01-01' });

                return year.status;
            });

            for (let n = 0; n < 10; n++) {
                redraw();
            }

            await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));
        });

        it('asks once for params the server refuses, then only once the backoff is over', async () => {
            fetchMock.mockResolvedValue(
                answering(422, {
                    message: 'The limit may not be greater than 1000.',
                }),
            );
            vi.spyOn(console, 'warn').mockImplementation(() => {});
            const statuses: string[] = [];
            const { redraw } = drawWidget(() => {
                const rows = useLazyWidgetData('rows');
                rows.load({ limit: 100000 });
                statuses.push(rows.status);

                return rows.status;
            });

            await waitFor(() => expect(statuses.at(-1)).toBe('error'));
            for (let n = 0; n < 10; n++) {
                redraw();
            }
            await settled();
            expect(fetchMock).toHaveBeenCalledTimes(1);

            wait(10_000);
            redraw();
            await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
            await waitFor(() => expect(statuses.at(-1)).toBe('error'));
            for (let n = 0; n < 10; n++) {
                redraw();
            }
            await settled();
            expect(fetchMock).toHaveBeenCalledTimes(2);
            vi.restoreAllMocks();
        });

        it('sends no more than the concurrent cap when the params change on every render', () => {
            fetchMock
                .mockReset()
                .mockImplementation(() => new Promise(() => {}));
            vi.spyOn(console, 'error').mockImplementation(() => {});
            vi.spyOn(console, 'warn').mockImplementation(() => {});
            let renders = 0;

            expect(() =>
                drawWidget(() => {
                    const year = useLazyWidgetData('year');
                    year.load({ n: renders++ });

                    return year.status;
                }),
            ).toThrow();

            expect(renders).toBeGreaterThan(MAX_CONCURRENT_LOADS);
            expect(fetchMock.mock.calls.length).toBeLessThanOrEqual(
                MAX_CONCURRENT_LOADS,
            );
            vi.restoreAllMocks();
        });
    });
});
