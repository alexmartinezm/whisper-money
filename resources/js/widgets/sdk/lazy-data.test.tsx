import { act, renderHook, waitFor } from '@testing-library/react';
import { type ReactNode, useEffect } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { insideTrustedClick } from '../testing/trusted-events';
import { WidgetSdkProvider, type WidgetSdkValue } from './context';
import {
    beginWidgetGesture,
    createWidgetFrameToken,
    type WidgetFrameToken,
} from './gesture';
import {
    LazyLoadFailure,
    lazyParamsKey,
    lazyRetryDelay,
    type LazyWidgetDataHost,
    readLazyParams,
    useLazyWidgetData,
} from './lazy-data';
import { WidgetGestureHost } from './user-gesture';
import { REFUSED } from './widget-input';

function sdkWith(lazyData?: LazyWidgetDataHost): WidgetSdkValue {
    return {
        data: {},
        accounts: {},
        categories: [],
        labels: [],
        state: { values: {} },
        lazyData,
        env: {
            theme: 'light',
            width: '1/2',
            height: 'm',
            isCompact: false,
            privacyMode: false,
            currency: 'EUR',
            locale: 'en-US',
        },
    };
}

function renderLazy(name: unknown, lazyData?: LazyWidgetDataHost) {
    return renderHook(({ name }) => useLazyWidgetData(name), {
        initialProps: { name },
        wrapper: ({ children }: { children: ReactNode }) => (
            <WidgetSdkProvider value={sdkWith(lazyData)}>
                {children}
            </WidgetSdkProvider>
        ),
    });
}

/** A promise settled from the test, to order the answers. */
function deferred<T>() {
    let resolve!: (value: T) => void;
    let reject!: (error: unknown) => void;
    const promise = new Promise<T>((yes, no) => {
        resolve = yes;
        reject = no;
    });

    return { promise, resolve, reject };
}

describe('useLazyWidgetData', () => {
    beforeEach(() => {
        vi.spyOn(console, 'warn').mockImplementation(() => {});
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.restoreAllMocks();
    });

    it('stays idle, reading nothing, until load() is called', () => {
        const load = vi.fn();
        const { result } = renderLazy('year', { load });

        expect(result.current).toMatchObject({
            status: 'idle',
            data: undefined,
        });
        expect(result.current.error).toBeUndefined();
        expect(load).not.toHaveBeenCalled();
    });

    it('goes through loading to success with the body the host reads', async () => {
        const answer = deferred<unknown>();
        const load = vi.fn(() => answer.promise);
        const { result } = renderLazy('year', { load });

        act(() => result.current.load({ from: '2025-12-01' }));

        expect(result.current.status).toBe('loading');
        expect(load).toHaveBeenCalledWith(
            'year',
            { from: '2025-12-01' },
            false,
        );

        await act(async () => answer.resolve({ data: [1, 2] }));

        expect(result.current).toMatchObject({
            status: 'success',
            data: { data: [1, 2] },
        });
    });

    it('passes no params as an empty object', () => {
        const load = vi.fn(() => new Promise(() => {}));
        const { result } = renderLazy('year', { load });

        act(() => result.current.load());

        expect(load).toHaveBeenCalledWith('year', {}, false);
    });

    it('ends in error with the reason, never throwing', async () => {
        const { result } = renderLazy('year', {
            load: () =>
                Promise.reject(new Error('The from field must be a date.')),
        });

        act(() => result.current.load({ from: 'nope' }));
        await waitFor(() => expect(result.current.status).toBe('error'));

        expect(result.current.error).toBe('The from field must be a date.');
        expect(result.current.data).toBeUndefined();
    });

    it('turns a host that throws, or no host at all, into an error', async () => {
        const throwing = renderLazy('year', {
            load: () => {
                throw new Error('boom');
            },
        });
        const missing = renderLazy('year');

        expect(() =>
            act(() => {
                throwing.result.current.load();
                missing.result.current.load();
            }),
        ).not.toThrow();

        await waitFor(() => {
            expect(throwing.result.current.error).toBe('boom');
            expect(missing.result.current.status).toBe('error');
        });
    });

    it('refuses params that are not an object, without asking the host', () => {
        const load = vi.fn();
        const { result } = renderLazy('year', { load });

        act(() =>
            result.current.load(['2025-01-01'] as unknown as Record<
                string,
                unknown
            >),
        );

        expect(result.current.status).toBe('error');
        expect(result.current.error).toContain(
            'load(params) takes a plain object',
        );
        expect(load).not.toHaveBeenCalled();
    });

    it('reuses what is loading or loaded for the same params, in any key order', async () => {
        const load = vi.fn(() => Promise.resolve({ ok: true }));
        const { result } = renderLazy('year', { load });

        act(() => result.current.load({ from: 'a', to: 'b' }));
        act(() => result.current.load({ to: 'b', from: 'a' }));
        await waitFor(() => expect(result.current.status).toBe('success'));
        act(() => result.current.load({ from: 'a', to: 'b' }));

        expect(load).toHaveBeenCalledTimes(1);
        expect(result.current.status).toBe('success');
    });

    it('does not loop when called from an effect on every render', async () => {
        const load = vi.fn(() => Promise.resolve({ ok: true }));
        const { result } = renderHook(
            () => {
                const year = useLazyWidgetData('year');
                useEffect(() => year.load({ from: 'a' }));

                return year;
            },
            {
                wrapper: ({ children }: { children: ReactNode }) => (
                    <WidgetSdkProvider value={sdkWith({ load })}>
                        {children}
                    </WidgetSdkProvider>
                ),
            },
        );

        await waitFor(() => expect(result.current.status).toBe('success'));

        expect(load).toHaveBeenCalledTimes(1);
    });

    it('lets the last call win, keeping the previous data while it loads', async () => {
        const first = deferred<unknown>();
        const second = deferred<unknown>();
        const third = deferred<unknown>();
        const answers = [first, second, third];
        const { result } = renderLazy('year', {
            load: () => answers.shift()!.promise,
        });

        act(() => result.current.load({ months: 6 }));
        await act(async () => first.resolve('six'));
        act(() => result.current.load({ months: 12 }));
        act(() => result.current.load({ months: 24 }));

        expect(result.current).toMatchObject({
            status: 'loading',
            data: 'six',
        });

        await act(async () => third.resolve('twenty-four'));
        await act(async () => second.resolve('twelve'));

        expect(result.current).toMatchObject({
            status: 'success',
            data: 'twenty-four',
        });
    });

    it('ignores the failure of a load another one replaced', async () => {
        const stale = deferred<unknown>();
        const answers = [stale.promise, Promise.resolve('fresh')];
        const { result } = renderLazy('year', {
            load: () => answers.shift()!,
        });

        act(() => result.current.load({ months: 6 }));
        act(() => result.current.load({ months: 12 }));
        await waitFor(() => expect(result.current.status).toBe('success'));
        await act(async () => stale.reject(new Error('late')));

        expect(result.current).toMatchObject({
            status: 'success',
            data: 'fresh',
        });
    });

    it('asks again for the same params once they failed only after the backoff', async () => {
        vi.useFakeTimers({ toFake: ['Date'] });
        const load = vi
            .fn()
            .mockRejectedValueOnce(new Error('down'))
            .mockResolvedValueOnce('up');
        const { result } = renderLazy('year', { load });

        act(() => result.current.load({ from: 'a' }));
        await waitFor(() => expect(result.current.status).toBe('error'));
        act(() => result.current.load({ from: 'a' }));

        expect(result.current).toMatchObject({
            status: 'error',
            error: 'down',
        });
        expect(load).toHaveBeenCalledTimes(1);

        vi.setSystemTime(Date.now() + lazyRetryDelay(1));
        act(() => result.current.load({ from: 'a' }));
        await waitFor(() => expect(result.current.status).toBe('success'));

        expect(result.current.data).toBe('up');
        expect(load).toHaveBeenCalledTimes(2);
    });

    it("waits for the host's own retry time when it gives one", async () => {
        vi.useFakeTimers({ toFake: ['Date'] });
        const load = vi.fn(() =>
            Promise.reject(
                new LazyLoadFailure(
                    'Too many lazy loads.',
                    Date.now() + 45_000,
                ),
            ),
        );
        const { result } = renderLazy('year', { load });

        await act(async () => result.current.load());
        await waitFor(() => expect(result.current.status).toBe('error'));
        vi.setSystemTime(Date.now() + 44_000);
        await act(async () => result.current.load());

        expect(load).toHaveBeenCalledTimes(1);

        vi.setSystemTime(Date.now() + 1_000);
        await act(async () => result.current.load());

        expect(load).toHaveBeenCalledTimes(2);
    });

    it('loads the same params again once the host changes', async () => {
        const load = vi.fn(() => Promise.resolve('data'));
        const first = { load };
        const second = { load };
        let lazyData: LazyWidgetDataHost = first;
        const { result, rerender } = renderHook(
            () => useLazyWidgetData('year'),
            {
                wrapper: ({ children }: { children: ReactNode }) => (
                    <WidgetSdkProvider value={sdkWith(lazyData)}>
                        {children}
                    </WidgetSdkProvider>
                ),
            },
        );

        act(() => result.current.load({ from: 'a' }));
        await waitFor(() => expect(result.current.status).toBe('success'));
        lazyData = second;
        rerender();
        act(() => result.current.load({ from: 'a' }));
        act(() => result.current.load({ from: 'a' }));
        await waitFor(() => expect(result.current.status).toBe('success'));

        expect(load).toHaveBeenCalledTimes(2);
    });

    it('starts idle again for another call name', async () => {
        const { result, rerender } = renderLazy('year', {
            load: () => Promise.resolve('year data'),
        });

        act(() => result.current.load());
        await waitFor(() => expect(result.current.status).toBe('success'));
        rerender({ name: 'month' });

        expect(result.current).toMatchObject({
            status: 'idle',
            data: undefined,
        });
    });
});

describe('a load that fails', () => {
    let frame: WidgetFrameToken;

    beforeEach(() => {
        frame = createWidgetFrameToken();
        vi.useFakeTimers({ toFake: ['Date'] });
        vi.spyOn(console, 'warn').mockImplementation(() => {});
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.restoreAllMocks();
    });

    /** A widget in its frame that calls load() on every render, as the review found. */
    function renderLoadingOnRender(load: LazyWidgetDataHost['load']) {
        // One host for the page's data generation, as the dashboard keeps it.
        const sdk = sdkWith({ load });
        let renders = 0;
        const rendered = renderHook(
            () => {
                renders++;
                const rows = useLazyWidgetData('rows');
                rows.load({ limit: 100000 });

                return rows;
            },
            {
                wrapper: ({ children }: { children: ReactNode }) => (
                    <WidgetSdkProvider value={sdk}>
                        <WidgetGestureHost frame={frame} options={{}}>
                            {children}
                        </WidgetGestureHost>
                    </WidgetSdkProvider>
                ),
            },
        );

        return { ...rendered, renders: () => renders };
    }

    /** Lets every answer on its way land. */
    const settled = () =>
        act(() => new Promise((resolve) => setTimeout(resolve, 20)));

    it('is asked once from a load() on every render, then not until the backoff ends', async () => {
        const load = vi.fn(() =>
            Promise.reject(
                new Error('The limit may not be greater than 1000.'),
            ),
        );
        const { result, rerender, renders } = renderLoadingOnRender(load);

        await waitFor(() => expect(result.current.status).toBe('error'));
        await settled();
        const rendersAfterError = renders();
        for (let n = 0; n < 10; n++) {
            rerender();
        }
        await settled();

        expect(load).toHaveBeenCalledTimes(1);
        expect(load).toHaveBeenCalledWith('rows', { limit: 100000 }, false);
        // It settles: the error does not render the widget again on its own.
        expect(renders()).toBe(rendersAfterError + 10);
        expect(result.current.error).toBe(
            'The limit may not be greater than 1000.',
        );

        vi.setSystemTime(Date.now() + lazyRetryDelay(1) - 1);
        rerender();
        await settled();
        expect(load).toHaveBeenCalledTimes(1);

        vi.setSystemTime(Date.now() + 1);
        rerender();
        await settled();
        expect(load).toHaveBeenCalledTimes(2);

        // The second failure waits longer.
        vi.setSystemTime(Date.now() + lazyRetryDelay(1));
        rerender();
        await settled();
        expect(load).toHaveBeenCalledTimes(2);
        vi.setSystemTime(Date.now() + lazyRetryDelay(2));
        rerender();
        await settled();
        expect(load).toHaveBeenCalledTimes(3);
    });

    it("is asked again at once from a user action on the widget's own frame, never another's", async () => {
        const load = vi.fn(() => Promise.reject(new Error('down')));
        const { result } = renderLoadingOnRender(load);

        await waitFor(() => expect(result.current.status).toBe('error'));
        await settled();

        insideTrustedClick((event) => {
            beginWidgetGesture(event, createWidgetFrameToken(), {});
            result.current.load({ limit: 100000 });
        });
        await settled();
        expect(load).toHaveBeenCalledTimes(1);

        insideTrustedClick((event) => {
            beginWidgetGesture(event, frame, {});
            result.current.load({ limit: 100000 });
        });
        await settled();
        expect(load).toHaveBeenCalledTimes(2);
        expect(load).toHaveBeenLastCalledWith('rows', { limit: 100000 }, true);
    });

    it('refuses params on every render without rendering again on its own', async () => {
        const load = vi.fn();
        const sdk = sdkWith({ load });
        let renders = 0;
        renderHook(
            () => {
                renders++;
                useLazyWidgetData('rows').load({ nested: { a: 1 } });
            },
            {
                wrapper: ({ children }: { children: ReactNode }) => (
                    <WidgetSdkProvider value={sdk}>
                        {children}
                    </WidgetSdkProvider>
                ),
            },
        );
        await settled();

        expect(renders).toBeLessThanOrEqual(3);
        expect(load).not.toHaveBeenCalled();
    });
});

describe('lazyParamsKey', () => {
    it('is the same whatever order the params come in', () => {
        expect(lazyParamsKey({ a: 1, b: [2] })).toBe(
            lazyParamsKey({ b: [2], a: 1 }),
        );
        expect(lazyParamsKey({ a: 1 })).not.toBe(lazyParamsKey({ a: 2 }));
    });
});

describe("the widget's params and answers", () => {
    beforeEach(() => {
        vi.spyOn(console, 'warn').mockImplementation(() => {});
    });

    afterEach(() => vi.restoreAllMocks());

    it("hands the host the SDK's frozen copy, never the widget's object", () => {
        const load = vi.fn(() => new Promise(() => {}));
        const { result } = renderLazy('year', { load });
        const months = ['2026-01', 3];
        const params = { from: '2026-01-01', months, all: false, n: 2 };

        act(() => result.current.load(params));

        const [name, sent] = load.mock.calls[0] as unknown as [
            string,
            Record<string, unknown>,
        ];
        expect(name).toBe('year');
        expect(sent).toEqual({
            from: '2026-01-01',
            months: ['2026-01', 3],
            all: false,
            n: 2,
        });
        expect(sent).not.toBe(params);
        expect(sent.months).not.toBe(months);
        expect(Object.getPrototypeOf(sent)).toBeNull();
        expect(Object.isFrozen(sent)).toBe(true);
        expect(Object.isFrozen(sent.months)).toBe(true);
    });

    it('never runs a getter, toJSON, toString or valueOf of the params', () => {
        const getter = vi.fn(() => '2026-01-01');
        const toJSON = vi.fn(() => ({ from: 'x' }));
        const toString = vi.fn(() => 'x');
        const valueOf = vi.fn(() => 1);
        const methods = () => ({ toJSON, toString, valueOf });
        const refused: unknown[] = [
            {
                get from() {
                    return getter();
                },
            },
            { from: methods() },
            { from: Object.assign(new String('2026-01-01'), methods()) },
            { months: [methods()] },
            { months: Object.assign(['a'], { 1: methods() }) },
            Object.assign(['2026-01-01'], methods()),
            new Date(),
            'from=2026-01-01',
            { nested: { from: 'a' } },
            { list: [['a']] },
            { list: [true] },
            { n: Infinity },
            { n: NaN },
            { empty: null },
            { from: 'x'.repeat(256) },
            { months: Array.from({ length: 101 }, () => 'a') },
            Object.fromEntries(
                Array.from({ length: 21 }, (_, index) => [`p${index}`, 1]),
            ),
            { 'not-a-name': 1 },
            { ['k'.repeat(65)]: 1 },
        ];

        for (const params of refused) {
            expect(readLazyParams(params)).toBe(REFUSED);
        }

        // A list carrying its own methods is read by index, not through them.
        expect(
            readLazyParams({ months: Object.assign(['a', 1], methods()) }),
        ).toEqual({ months: ['a', 1] });
        // An undefined param is left out, as JSON leaves it out.
        expect(readLazyParams({ from: '2026-01-01', to: undefined })).toEqual({
            from: '2026-01-01',
        });
        // A param named __proto__ stays a param, never a prototype.
        const proto = readLazyParams(JSON.parse('{"__proto__": "x"}'));
        expect(proto).not.toBe(REFUSED);
        expect(Object.getPrototypeOf(proto)).toBeNull();

        expect(getter).not.toHaveBeenCalled();
        expect(toJSON).not.toHaveBeenCalled();
        expect(toString).not.toHaveBeenCalled();
        expect(valueOf).not.toHaveBeenCalled();
    });

    it('refuses a call name that is not a string, without asking the host', () => {
        const load = vi.fn();
        const toString = vi.fn(() => 'year');
        const { result } = renderLazy({ toString }, { load });

        act(() => result.current.load());

        expect(result.current.status).toBe('error');
        expect(load).not.toHaveBeenCalled();
        expect(toString).not.toHaveBeenCalled();
    });

    it('hands the widget a frozen answer and a frozen result', async () => {
        const { result } = renderLazy('year', {
            load: () => Promise.resolve({ data: [{ amount: 1 }] }),
        });

        expect(Object.isFrozen(result.current)).toBe(true);
        expect(Object.isFrozen(result.current.load)).toBe(true);

        act(() => result.current.load());
        await waitFor(() => expect(result.current.status).toBe('success'));

        const answer = result.current.data as { data: { amount: number }[] };
        expect(Object.isFrozen(answer)).toBe(true);
        expect(Object.isFrozen(answer.data[0])).toBe(true);
        expect(Object.isFrozen(result.current)).toBe(true);
    });

    it("says why a load failed only with the host's own Error message", async () => {
        const { result } = renderLazy('year', {
            load: () => Promise.reject({ message: 'not an Error' }),
        });

        act(() => result.current.load());
        await waitFor(() => expect(result.current.status).toBe('error'));

        expect(result.current.error).toBe('The lazy data could not be loaded.');
    });

    it('asks once when load() is called during every render with the same params', async () => {
        const load = vi.fn(() => Promise.resolve({ ok: true }));
        const { result } = renderHook(
            () => {
                const year = useLazyWidgetData('year');
                year.load({ from: '2026-01-01' });

                return year;
            },
            {
                wrapper: ({ children }: { children: ReactNode }) => (
                    <WidgetSdkProvider value={sdkWith({ load })}>
                        {children}
                    </WidgetSdkProvider>
                ),
            },
        );

        await waitFor(() => expect(result.current.status).toBe('success'));

        expect(load).toHaveBeenCalledTimes(1);
    });
});
