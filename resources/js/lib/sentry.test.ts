import type { Breadcrumb, Event } from '@sentry/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    isBrowserExtensionNoise,
    isChunkLoadErrorEvent,
    isFacebookInAppBrowserJavaBridgeNoise,
    isLocalHostname,
    isOutlookSafeLinksNoise,
    isPostMessageDataCloneNoise,
    isSafariCashbackExtensionNoise,
    SENTRY_COLLECTION_OPTIONS,
    SENTRY_DATA_COLLECTION,
    SENTRY_SESSION_LIFECYCLE,
    withoutExchangeRateQuery,
} from './sentry';

function exceptionEvent(type: string, value: string): Event {
    return { exception: { values: [{ type, value }] } };
}

describe('withoutExchangeRateQuery', () => {
    const PRICE_QUERY = 'from=BTC&to=EUR&amount=100000&date=2026-06-03';

    // The shape the browser SDK's breadcrumbs integration gives a completed
    // fetch or XHR request: the URL as the page passed it, under data.url.
    function httpBreadcrumb(category: 'fetch' | 'xhr', url: string) {
        return {
            category,
            type: 'http',
            level: 'info',
            data: { method: 'GET', url, status_code: 200 },
        } satisfies Breadcrumb;
    }

    it.each([
        ['fetch', `/api/exchange-rate?${PRICE_QUERY}`, '/api/exchange-rate'],
        [
            'fetch',
            `https://whisper.money/api/exchange-rate?${PRICE_QUERY}`,
            'https://whisper.money/api/exchange-rate',
        ],
        ['xhr', `/api/exchange-rate?${PRICE_QUERY}`, '/api/exchange-rate'],
        [
            'xhr',
            `https://whisper.money/api/exchange-rate?${PRICE_QUERY}#rate`,
            'https://whisper.money/api/exchange-rate',
        ],
    ] as const)(
        'drops the query of a %s breadcrumb for %s',
        (category, url, expectedUrl) => {
            const cleaned = withoutExchangeRateQuery(
                httpBreadcrumb(category, url),
            );

            expect(cleaned).toStrictEqual(
                httpBreadcrumb(category, expectedUrl),
            );
            expect(JSON.stringify(cleaned)).not.toMatch(/BTC|100000|2026/);
        },
    );

    it.each([
        '/api/exchange-rates?from=BTC&to=EUR',
        '/app/api/exchange-rate?from=BTC&to=EUR',
        '/transactions?search=api/exchange-rate',
        '/api/accounts?page=2',
    ])('leaves an HTTP breadcrumb for %s as it is', (url) => {
        const breadcrumb = httpBreadcrumb('fetch', url);

        expect(withoutExchangeRateQuery(breadcrumb)).toBe(breadcrumb);
    });

    it('leaves a navigation breadcrumb as it is', () => {
        const breadcrumb: Breadcrumb = {
            category: 'navigation',
            data: {
                from: '/transactions',
                to: `/api/exchange-rate?${PRICE_QUERY}`,
            },
        };

        expect(withoutExchangeRateQuery(breadcrumb)).toBe(breadcrumb);
    });

    it('leaves a console breadcrumb as it is', () => {
        const breadcrumb: Breadcrumb = {
            category: 'console',
            level: 'warning',
            message: 'Price request failed',
            data: { arguments: ['Price request failed'], logger: 'console' },
        };

        expect(withoutExchangeRateQuery(breadcrumb)).toBe(breadcrumb);
    });

    it('leaves an HTTP breadcrumb with no data as it is', () => {
        const breadcrumb: Breadcrumb = { category: 'fetch', type: 'http' };

        expect(withoutExchangeRateQuery(breadcrumb)).toBe(breadcrumb);
    });
});

describe('isPageLeaveAbortNoise', () => {
    // The flag lives at module scope and is deliberately one-way, so each case
    // needs its own instance of the pair rather than a reset helper.
    async function freshModules() {
        vi.resetModules();

        return {
            ...(await import('./leave-page')),
            ...(await import('./sentry')),
        };
    }

    const realLocation = window.location;

    beforeEach(() => {
        Object.defineProperty(window, 'location', {
            configurable: true,
            writable: true,
            value: { href: 'https://whisper.money/onboarding' },
        });
    });

    afterEach(() => {
        Object.defineProperty(window, 'location', {
            configurable: true,
            writable: true,
            value: realLocation,
        });
    });

    it('keeps network failures while the user is still on the page', async () => {
        const { isPageLeaveAbortNoise } = await freshModules();

        expect(
            isPageLeaveAbortNoise(
                exceptionEvent('AxiosError', 'Network Error'),
            ),
        ).toBe(false);
    });

    it.each([
        ['AxiosError', 'Network Error'],
        ['AxiosError', 'Request aborted'],
        // Inertia's own shape: HttpError appends the request URL to the message,
        // so a bare "Network error" is not what actually reaches Sentry.
        [
            'HttpNetworkError',
            'Network error (https://whisper.money/onboarding?step=create-account)',
        ],
        ['TypeError', 'Failed to fetch'],
        ['TypeError', 'Load failed'],
    ])(
        'drops a %s "%s" caused by the navigation we started',
        async (type, value) => {
            const { leavePage, isPageLeaveAbortNoise } = await freshModules();

            leavePage('https://bank.example/authorize');

            expect(window.location.href).toBe('https://bank.example/authorize');
            expect(isPageLeaveAbortNoise(exceptionEvent(type, value))).toBe(
                true,
            );
        },
    );

    it('keeps a genuine crash that happens while leaving', async () => {
        const { leavePage, isPageLeaveAbortNoise } = await freshModules();

        leavePage('https://bank.example/authorize');

        expect(
            isPageLeaveAbortNoise(
                exceptionEvent(
                    'TypeError',
                    "undefined is not an object (evaluating 'e.features.cashflow')",
                ),
            ),
        ).toBe(false);
    });

    it('keeps a chunk load failure, which starts the same way', async () => {
        const { leavePage, isPageLeaveAbortNoise } = await freshModules();

        leavePage('https://bank.example/authorize');

        expect(
            isPageLeaveAbortNoise(
                exceptionEvent(
                    'TypeError',
                    'Failed to fetch dynamically imported module: https://whisper.money/build/assets/accounts-BO3xxENF.js',
                ),
            ),
        ).toBe(false);
    });

    it('keeps an event carrying no exception at all', async () => {
        const { leavePage, isPageLeaveAbortNoise } = await freshModules();

        leavePage('https://bank.example/authorize');

        expect(isPageLeaveAbortNoise({ message: 'Network Error' })).toBe(false);
    });
});

describe('isChunkLoadErrorEvent', () => {
    it('drops recoverable Vite dynamic import failures', () => {
        const event: Event = {
            exception: {
                values: [
                    {
                        type: 'TypeError',
                        value: 'Failed to fetch dynamically imported module: https://whisper.money/build/assets/accounts-BO3xxENF.js',
                    },
                ],
            },
        };

        expect(isChunkLoadErrorEvent(event)).toBe(true);
    });

    it('keeps unrelated TypeError events', () => {
        const event: Event = {
            exception: {
                values: [
                    {
                        type: 'TypeError',
                        value: 'Cannot read properties of undefined',
                    },
                ],
            },
        };

        expect(isChunkLoadErrorEvent(event)).toBe(false);
    });
});

describe('isFacebookInAppBrowserJavaBridgeNoise', () => {
    it('drops Facebook Android webview Java bridge shutdown errors', () => {
        const event: Event = {
            exception: {
                values: [
                    {
                        type: 'Error',
                        value: 'Error invoking postMessage: Java object is gone',
                        stacktrace: {
                            frames: [
                                {
                                    filename:
                                        'iabjs://navigation_performance_logger_android',
                                    function: 'U',
                                },
                            ],
                        },
                    },
                ],
            },
        };

        expect(isFacebookInAppBrowserJavaBridgeNoise(event)).toBe(true);
    });

    it('keeps matching messages without the Facebook webview frame', () => {
        const event: Event = {
            exception: {
                values: [
                    {
                        type: 'Error',
                        value: 'Error invoking postMessage: Java object is gone',
                        stacktrace: {
                            frames: [
                                {
                                    filename: '/build/assets/app.js',
                                    function: 'postMessage',
                                },
                            ],
                        },
                    },
                ],
            },
        };

        expect(isFacebookInAppBrowserJavaBridgeNoise(event)).toBe(false);
    });
});

describe('isSafariCashbackExtensionNoise', () => {
    it('drops Safari cashback extension response handler errors', () => {
        const event: Event = {
            exception: {
                values: [
                    {
                        type: 'TypeError',
                        value: "undefined is not an object (evaluating 'response.cashbackReminder')",
                        stacktrace: {
                            frames: [
                                {
                                    filename: 'webkit-masked-url://hidden/',
                                    function: 'onResponse',
                                },
                            ],
                        },
                    },
                ],
            },
        };

        expect(isSafariCashbackExtensionNoise(event)).toBe(true);
    });

    it('keeps cashback errors from application code', () => {
        const event: Event = {
            exception: {
                values: [
                    {
                        type: 'TypeError',
                        value: "undefined is not an object (evaluating 'response.cashbackReminder')",
                        stacktrace: {
                            frames: [
                                {
                                    filename: '/build/assets/app.js',
                                    function: 'handleResponse',
                                },
                            ],
                        },
                    },
                ],
            },
        };

        expect(isSafariCashbackExtensionNoise(event)).toBe(false);
    });
});

describe('isOutlookSafeLinksNoise', () => {
    it('drops the Outlook Safe Links scanner rejection', () => {
        // Arrives with no stacktrace: the scanner's bridge object rejects, and
        // Sentry's global handler only has the stringified value to report.
        const event = exceptionEvent(
            'UnhandledRejection',
            'Non-Error promise rejection captured with value: Object Not Found Matching Id:2, MethodName:update, ParamCount:4',
        );

        expect(isOutlookSafeLinksNoise(event)).toBe(true);
    });

    it('keeps other non-Error promise rejections', () => {
        const event = exceptionEvent(
            'UnhandledRejection',
            'Non-Error promise rejection captured with value: [object Object]',
        );

        expect(isOutlookSafeLinksNoise(event)).toBe(false);
    });

    it('keeps a rejection that only echoes the scanner wording', () => {
        // Without the Id/ParamCount numbers it is not the scanner's fingerprint,
        // so the filter must stay out of the way rather than match the words.
        const event = exceptionEvent(
            'UnhandledRejection',
            'Non-Error promise rejection captured with value: Object Not Found Matching Id, MethodName, ParamCount',
        );

        expect(isOutlookSafeLinksNoise(event)).toBe(false);
    });
});

describe('isPostMessageDataCloneNoise', () => {
    it('drops browser postMessage DataCloneError noise', () => {
        const event: Event = {
            exception: {
                values: [
                    {
                        type: 'DataCloneError',
                        value: 'The object can not be cloned.',
                        stacktrace: {
                            frames: [
                                {
                                    function: 'Window.postMessage',
                                },
                            ],
                        },
                    },
                ],
            },
        };

        expect(isPostMessageDataCloneNoise(event)).toBe(true);
    });

    it('keeps other DataCloneError events without postMessage frames', () => {
        const event: Event = {
            exception: {
                values: [
                    {
                        type: 'DataCloneError',
                        value: 'The object can not be cloned.',
                        stacktrace: {
                            frames: [
                                {
                                    function: 'structuredClone',
                                },
                            ],
                        },
                    },
                ],
            },
        };

        expect(isPostMessageDataCloneNoise(event)).toBe(false);
    });
});

describe('isBrowserExtensionNoise', () => {
    it('drops errors thrown entirely inside a browser extension script', () => {
        const event: Event = {
            exception: {
                values: [
                    {
                        type: 'i',
                        value: 'Failed to connect to MetaMask',
                        stacktrace: {
                            frames: [
                                {
                                    filename:
                                        'chrome-extension://nkbihfbeogaeaoehlefnkodbefgpgknn/scripts/inpage.js',
                                    function: 'Object.connect',
                                },
                            ],
                        },
                    },
                ],
            },
        };

        expect(isBrowserExtensionNoise(event)).toBe(true);
    });

    it('drops errors that crash in an injected extension script behind an app wrapper frame', () => {
        const event: Event = {
            exception: {
                values: [
                    {
                        type: 'Error',
                        value: "Cannot read properties of undefined (reading 'sendMessage')",
                        stacktrace: {
                            frames: [
                                {
                                    filename: '/build/assets/app-DTyIdEGx.js',
                                    function: 'a',
                                },
                                {
                                    filename:
                                        'chrome-extension://dmkamcknogkgcdfhhbddcghachkejeap/injectedScript.bundle.js',
                                    function: 'n',
                                },
                            ],
                        },
                    },
                ],
            },
        };

        expect(isBrowserExtensionNoise(event)).toBe(true);
    });

    it('keeps application errors with no extension frames', () => {
        const event: Event = {
            exception: {
                values: [
                    {
                        type: 'AxiosError',
                        value: 'Network Error',
                        stacktrace: {
                            frames: [
                                {
                                    filename: '/build/assets/app-DWXGp9uF.js',
                                    function: 'Za.request',
                                },
                                {
                                    filename: '/build/assets/app-DWXGp9uF.js',
                                    function: 'T.onerror',
                                },
                            ],
                        },
                    },
                ],
            },
        };

        expect(isBrowserExtensionNoise(event)).toBe(false);
    });

    it('keeps application errors when the extension frame is not where it crashed', () => {
        const event: Event = {
            exception: {
                values: [
                    {
                        type: 'TypeError',
                        value: 'Cannot read properties of null',
                        stacktrace: {
                            frames: [
                                {
                                    filename:
                                        'chrome-extension://abcdefghijklmnop/inject.js',
                                    function: 'wrap',
                                },
                                {
                                    filename: '/build/assets/app.js',
                                    function: 'handleClick',
                                },
                            ],
                        },
                    },
                ],
            },
        };

        expect(isBrowserExtensionNoise(event)).toBe(false);
    });
});

describe('isUnattendedRequestNoise', () => {
    async function freshModulesWithFakedRouter() {
        vi.resetModules();
        const listeners: Record<string, (e: unknown) => void> = {};
        vi.doMock('@inertiajs/react', () => ({
            router: {
                on: (name: string, cb: (e: unknown) => void) => {
                    listeners[name] = cb;

                    return () => delete listeners[name];
                },
            },
        }));

        const tracker = await import('./unattended-requests');
        const sentry = await import('./sentry');
        tracker.trackUnattendedRequests();

        return { ...tracker, ...sentry, listeners };
    }

    afterEach(() => {
        vi.useRealTimers();
        vi.doUnmock('@inertiajs/react');
    });

    function networkError(url: string): Event {
        return {
            exception: {
                values: [
                    {
                        type: 'HttpNetworkError',
                        value: `Network error (${url})`,
                    },
                ],
            },
        };
    }

    it('drops the failure of a page we only guessed at', async () => {
        const { isUnattendedRequestNoise, listeners } =
            await freshModulesWithFakedRouter();

        // Hovering the sidebar prefetches Cashflow from whatever page you are on.
        listeners.prefetching?.({
            detail: {
                visit: { url: new URL('https://whisper.money/cashflow') },
            },
        });

        expect(
            isUnattendedRequestNoise(
                networkError('https://whisper.money/cashflow'),
            ),
        ).toBe(true);
    });

    it('drops the failure of a poll running in the background', async () => {
        const { isUnattendedRequestNoise, listeners } =
            await freshModulesWithFakedRouter();

        // The onboarding create-account step reloads every 4s to notice a bank
        // that finished connecting somewhere else.
        listeners.before?.({
            detail: {
                visit: {
                    url: new URL('https://whisper.money/onboarding'),
                    prefetch: false,
                    poll: true,
                },
            },
        });

        expect(
            isUnattendedRequestNoise(
                networkError('https://whisper.money/onboarding'),
            ),
        ).toBe(true);
    });

    it('keeps the failure of a navigation someone was waiting for', async () => {
        const { isUnattendedRequestNoise } =
            await freshModulesWithFakedRouter();

        // Never prefetched, so this is a click that went nowhere - the case the
        // suppression must not swallow.
        expect(
            isUnattendedRequestNoise(
                networkError('https://whisper.money/budgets'),
            ),
        ).toBe(false);
    });

    it('stops attributing a prefetch once its window has passed', async () => {
        const { isUnattendedRequestNoise, listeners } =
            await freshModulesWithFakedRouter();

        listeners.prefetching?.({
            detail: {
                visit: { url: new URL('https://whisper.money/cashflow') },
            },
        });

        vi.setSystemTime(Date.now() + 61_000);

        expect(
            isUnattendedRequestNoise(
                networkError('https://whisper.money/cashflow'),
            ),
        ).toBe(false);
    });

    it('keeps a network error that is not Inertia-shaped', async () => {
        const { isUnattendedRequestNoise } =
            await freshModulesWithFakedRouter();

        expect(
            isUnattendedRequestNoise({
                exception: {
                    values: [{ type: 'AxiosError', value: 'Network Error' }],
                },
            }),
        ).toBe(false);
    });

    it('keeps the failure of a click that landed on our in-flight prefetch', async () => {
        const { isUnattendedRequestNoise, listeners } =
            await freshModulesWithFakedRouter();

        listeners.prefetching?.({
            detail: {
                visit: { url: new URL('https://whisper.money/cashflow') },
            },
        });

        // Clicking while the prefetch is still in flight hands the user that same
        // request, progress bar and all - so from here its failure is theirs.
        listeners.before?.({
            detail: {
                visit: {
                    url: new URL('https://whisper.money/cashflow'),
                    prefetch: false,
                },
            },
        });

        expect(
            isUnattendedRequestNoise(
                networkError('https://whisper.money/cashflow'),
            ),
        ).toBe(false);
    });

    it('still ignores a prefetch that starts while another page is loading', async () => {
        const { isUnattendedRequestNoise, listeners } =
            await freshModulesWithFakedRouter();

        listeners.before?.({
            detail: {
                visit: {
                    url: new URL('https://whisper.money/budgets'),
                    prefetch: false,
                },
            },
        });
        listeners.prefetching?.({
            detail: {
                visit: { url: new URL('https://whisper.money/cashflow') },
            },
        });

        expect(
            isUnattendedRequestNoise(
                networkError('https://whisper.money/cashflow'),
            ),
        ).toBe(true);
    });
});

describe('isLocalHostname', () => {
    it.each([
        'localhost',
        'LOCALHOST',
        'localhost.',
        'dev.whisper.money.localhost',
        '127.0.0.1',
        '127.1.2.3',
        '[::1]',
        '::1',
        '0.0.0.0',
    ])('treats %s as local', (hostname) => {
        expect(isLocalHostname(hostname)).toBe(true);
    });

    it.each([
        'whisper.money',
        'www.whisper.money',
        'localhost.whisper.money',
        'mylocalhost',
        '127.0.0.1.nip.io',
        '10.0.0.1',
        '192.168.1.10',
    ])('reports from %s', (hostname) => {
        expect(isLocalHostname(hostname)).toBe(false);
    });
});

describe('what the browser SDK collects', () => {
    // frameContextLines is left unset: only the contextLines integration,
    // which the app does not install, reads it.
    it('sets every key that decides what is collected, collecting only what 10.x did', () => {
        expect(SENTRY_DATA_COLLECTION).toStrictEqual({
            userInfo: true,
            httpHeaders: { request: true, response: false },
            urlQueryParams: true,
            cookies: false,
            httpBodies: [],
            graphQL: { document: false, variables: false },
            genAI: { inputs: false, outputs: false },
            mcp: { inputs: false, outputs: false },
            databaseQueryData: false,
            queues: false,
            stackFrameVariables: false,
        });
    });

    it('attaches no synthetic stack trace and keeps client reports', () => {
        expect(SENTRY_COLLECTION_OPTIONS).toStrictEqual({
            dataCollection: SENTRY_DATA_COLLECTION,
            attachStacktrace: false,
            sendClientReports: true,
        });
    });

    it('starts a session on page load and on every navigation', () => {
        expect(SENTRY_SESSION_LIFECYCLE).toBe('route');
    });
});
