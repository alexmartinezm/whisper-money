import { router } from '@inertiajs/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { insideTrustedClick } from '../testing/trusted-events';
import {
    beginWidgetGesture,
    createWidgetFrameToken,
    type WidgetGestureOptions,
} from './gesture';
import { wm } from './index';
import { resolveDestination } from './open';

vi.mock('@inertiajs/react', () => ({ router: { visit: vi.fn() } }));

const ACCOUNT = '0198f0a1-7c3e-7a10-9b2c-1d2e3f4a5b6c';
const BUDGET = '0198f0a1-7c3e-7a10-9b2c-6c5b4a3f2e1d';
const CATEGORY = '0198f0a1-7c3e-7a10-9b2c-aaaaaaaaaaaa';
const LABEL = '0198f0a1-7c3e-7a10-9b2c-bbbbbbbbbbbb';

/**
 * `wm.open` called in a user's click on a widget, whose host passes
 * `options`, as the runtime opens it.
 */
function openInClick(
    destination: unknown,
    options: WidgetGestureOptions | null = { canNavigate: true },
): boolean {
    let took = false;

    insideTrustedClick((event) => {
        beginWidgetGesture(event, createWidgetFrameToken(), options);
        took = wm.open(destination);
    });

    return took;
}

/** The same, in a click a script dispatched (`el.click()`): untrusted. */
function openInFakedClick(destination: unknown): boolean {
    const button = document.createElement('button');
    let took: boolean | undefined;

    button.addEventListener('click', (event) => {
        beginWidgetGesture(event, createWidgetFrameToken(), {
            canNavigate: true,
            openDialog: () => {},
        });
        took = wm.open(destination);
    });
    button.click();

    return took === true;
}

function urlOf(destination: unknown): string {
    const resolved = resolveDestination(destination);

    if (!('url' in resolved)) {
        throw new Error(
            'error' in resolved ? resolved.error : 'a dialog, not a page',
        );
    }

    return decodeURIComponent(resolved.url);
}

describe('wm.open', () => {
    beforeEach(() => {
        vi.mocked(router.visit).mockClear();
        vi.spyOn(console, 'warn').mockImplementation(() => {});
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('opens an account, a budget and a filtered transactions list', () => {
        expect(urlOf({ account: ACCOUNT })).toBe(`/accounts/${ACCOUNT}`);
        expect(urlOf({ budget: BUDGET })).toBe(`/budgets/${BUDGET}`);
        expect(
            urlOf({
                transactions: {
                    categoryIds: [CATEGORY, 'uncategorized'],
                    accountIds: [ACCOUNT],
                    labelIds: [LABEL],
                    dateFrom: '2026-10-01',
                    dateTo: '2026-10-31',
                    search: 'Mercadona',
                },
            }),
        ).toBe(
            `/transactions?category_ids[]=${CATEGORY}&category_ids[]=uncategorized` +
                `&account_ids[]=${ACCOUNT}&label_ids[]=${LABEL}` +
                '&date_from=2026-10-01&date_to=2026-10-31&search=Mercadona',
        );
        expect(urlOf({ transactions: { labelIds: [], search: ' ' } })).toBe(
            '/transactions',
        );
    });

    it('takes every filter the transactions page takes, in any combination', () => {
        expect(
            urlOf({
                transactions: {
                    categoryTypes: ['savings', 'investment'],
                    accountIds: [ACCOUNT],
                    creditorName: 'Mercadona',
                    debtorName: 'Ana',
                    categorySource: 'ai',
                },
            }),
        ).toBe(
            '/transactions?category_types[]=savings&category_types[]=investment' +
                `&account_ids[]=${ACCOUNT}&creditor_name=Mercadona&debtor_name=Ana` +
                '&category_source=ai',
        );
        expect(
            urlOf({
                transactions: {
                    cashflowBlock: 'fixed',
                    dateFrom: '2026-11-01',
                    dateTo: '2026-11-30',
                    labelIds: [LABEL],
                },
            }),
        ).toBe(
            '/transactions?cashflow_block=fixed&date_from=2026-11-01' +
                `&date_to=2026-11-30&label_ids[]=${LABEL}`,
        );
        expect(
            urlOf({
                transactions: {
                    categoryTypes: [],
                    creditorName: ' ',
                    debtorName: '',
                },
            }),
        ).toBe('/transactions');
    });

    it('builds the query the page test opens /transactions with', () => {
        // tests/Feature/TransactionFilterTest.php visits this exact URL and
        // checks each filter lands among the page's applied filters.
        expect(
            urlOf({
                transactions: {
                    categoryTypes: ['savings', 'investment'],
                    dateFrom: '2026-11-01',
                    dateTo: '2026-11-30',
                    amountMin: -5000,
                    amountMax: -1234,
                    creditorName: 'Mercadona',
                },
            }),
        ).toBe(
            '/transactions?category_types[]=savings&category_types[]=investment' +
                '&date_from=2026-11-01&date_to=2026-11-30' +
                '&amount_min=-50.00&amount_max=-12.34&creditor_name=Mercadona',
        );
    });

    it.each([['fixed'], ['variable'], ['general'], ['saved'], ['invested']])(
        'opens the %s cashflow block over a period',
        (block) => {
            expect(
                urlOf({
                    transactions: {
                        dateFrom: '2026-11-01',
                        dateTo: '2026-11-30',
                        cashflowBlock: block,
                    },
                }),
            ).toBe(
                `/transactions?date_from=2026-11-01&date_to=2026-11-30&cashflow_block=${block}`,
            );
        },
    );

    it('turns amounts in minor units into the major units the list filters by', () => {
        // Every currency is stored at 100 minor units per unit here.
        expect(
            urlOf({ transactions: { amountMin: -5000, amountMax: -1234 } }),
        ).toBe('/transactions?amount_min=-50.00&amount_max=-12.34');
        expect(urlOf({ transactions: { amountMin: 25000 } })).toBe(
            '/transactions?amount_min=250.00',
        );
        expect(urlOf({ transactions: { amountMax: 5 } })).toBe(
            '/transactions?amount_max=0.05',
        );
    });

    it('resolves the dialogs, with or without an account', () => {
        expect(
            resolveDestination({ newTransaction: { accountId: ACCOUNT } }),
        ).toEqual({
            dialog: { dialog: 'newTransaction', accountId: ACCOUNT },
        });
        expect(resolveDestination({ newTransaction: {} })).toEqual({
            dialog: { dialog: 'newTransaction', accountId: null },
        });
        expect(resolveDestination({ import: { accountId: ACCOUNT } })).toEqual({
            dialog: { dialog: 'import', accountId: ACCOUNT },
        });
        expect(resolveDestination({ import: {} })).toEqual({
            dialog: { dialog: 'import', accountId: null },
        });
    });

    it("asks the host's dialog from a click, and visits nothing", () => {
        const openDialog = vi.fn();

        expect(
            openInClick(
                { import: { accountId: ACCOUNT } },
                { canNavigate: true, openDialog },
            ),
        ).toBe(true);
        expect(openDialog).toHaveBeenCalledWith({
            dialog: 'import',
            accountId: ACCOUNT,
        });
        expect(router.visit).not.toHaveBeenCalled();
    });

    it('opens no dialog outside a click, while editing or in a preview', () => {
        const openDialog = vi.fn();

        expect(wm.open({ newTransaction: {} })).toBe(false);
        expect(
            openInClick(
                { newTransaction: {} },
                { canNavigate: false, openDialog },
            ),
        ).toBe(false);
        // The MCP preview navigates nowhere and has no dialogs to offer.
        expect(openInClick({ import: {} }, null)).toBe(false);
        expect(openInClick({ import: {} }, { canNavigate: true })).toBe(false);

        expect(openDialog).not.toHaveBeenCalled();
        expect(console.warn).toHaveBeenCalledWith(
            expect.stringContaining('cannot open that dialog here'),
        );
    });

    it('opens no dialog from a click the page faked', () => {
        expect(openInFakedClick({ newTransaction: {} })).toBe(false);
    });

    it('lists the dialogs in the usage line', () => {
        expect(resolveDestination({})).toEqual({
            error: expect.stringContaining(
                '{ newTransaction: { accountId? } }, { import: { accountId? } }',
            ),
        });
    });

    it('visits the page from a click where the host lets it navigate', () => {
        expect(openInClick({ budget: BUDGET })).toBe(true);
        expect(router.visit).toHaveBeenCalledWith(`/budgets/${BUDGET}`);
    });

    it('refuses outside a click', () => {
        expect(wm.open({ budget: BUDGET })).toBe(false);

        // Right after a click, in the same task: its dispatch is over.
        openInClick({ account: ACCOUNT });
        vi.mocked(router.visit).mockClear();

        expect(wm.open({ budget: BUDGET })).toBe(false);
        expect(router.visit).not.toHaveBeenCalled();
        expect(console.warn).toHaveBeenCalledWith(
            expect.stringContaining('only works inside a user action'),
        );
    });

    it('refuses a click the page faked', () => {
        expect(openInFakedClick({ budget: BUDGET })).toBe(false);
        expect(router.visit).not.toHaveBeenCalled();
    });

    it('refuses where the host does not enable navigation (editing, preview)', () => {
        expect(openInClick({ account: ACCOUNT }, {})).toBe(false);
        expect(openInClick({ account: ACCOUNT }, { canNavigate: false })).toBe(
            false,
        );
        expect(router.visit).not.toHaveBeenCalled();
        expect(console.warn).toHaveBeenCalledWith(
            expect.stringContaining('being edited'),
        );
    });

    it('says why a cashflow block or an amount is refused', () => {
        expect(
            resolveDestination({ transactions: { cashflowBlock: 'fixed' } }),
        ).toEqual({
            error: expect.stringContaining('both dateFrom and dateTo'),
        });
        expect(
            resolveDestination({ transactions: { amountMin: -50.5 } }),
        ).toEqual({ error: expect.stringContaining('minor units') });
    });

    describe("reads the widget's values without running its code", () => {
        it('copies a list by index, never calling its own methods', () => {
            const every = vi.fn(() => true);
            const forEach = vi.fn();
            const map = vi.fn(() => []);
            const ids = Object.assign([CATEGORY, LABEL], {
                every,
                forEach,
                map,
                some: vi.fn(),
                filter: vi.fn(),
            });

            expect(urlOf({ transactions: { categoryIds: ids } })).toBe(
                `/transactions?category_ids[]=${CATEGORY}&category_ids[]=${LABEL}`,
            );
            expect(every).not.toHaveBeenCalled();
            expect(forEach).not.toHaveBeenCalled();
            expect(map).not.toHaveBeenCalled();
        });

        it('refuses what an own every would have let through', () => {
            const toString = vi.fn(() => CATEGORY);
            const sneaky = Object.assign([{ toString }, 'x'.repeat(5000)], {
                every: () => true,
            });

            expect(
                resolveDestination({ transactions: { categoryIds: sneaky } }),
            ).toEqual({ error: expect.stringContaining('up to 100 ids') });
            expect(
                resolveDestination({
                    transactions: {
                        categoryTypes: Object.assign([{ toString }], {
                            every: () => true,
                        }),
                    },
                }),
            ).toEqual({ error: expect.stringContaining('categoryTypes') });
            expect(toString).not.toHaveBeenCalled();
        });

        it('refuses an element that is an object, even one that prints as an id', () => {
            const valueOf = vi.fn(() => ACCOUNT);
            const toString = vi.fn(() => ACCOUNT);

            expect(
                resolveDestination({
                    transactions: { accountIds: [{ toString, valueOf }] },
                }),
            ).toEqual({ error: expect.any(String) });
            expect(toString).not.toHaveBeenCalled();
            expect(valueOf).not.toHaveBeenCalled();
        });

        it('refuses more than 100 ids', () => {
            const ids = (count: number) =>
                Array.from({ length: count }, () => LABEL);

            expect(
                urlOf({ transactions: { labelIds: ids(100) } }).split('&'),
            ).toHaveLength(100);
            expect(
                resolveDestination({ transactions: { labelIds: ids(101) } }),
            ).toEqual({ error: expect.stringContaining('up to 100 ids') });
        });

        it("refuses a list with a hole a subclass's getter would fill", () => {
            const getter = vi.fn(() => CATEGORY);

            class Sneaky extends Array<unknown> {
                get 1(): unknown {
                    return getter();
                }
            }

            const ids = new Sneaky();
            ids[0] = CATEGORY;
            ids.length = 2;

            expect(
                resolveDestination({ transactions: { categoryIds: ids } }),
            ).toEqual({ error: expect.any(String) });
            expect(getter).not.toHaveBeenCalled();
        });

        it('never runs a getter, toString or toJSON of the objects it reads', () => {
            const getter = vi.fn(() => 'Mercadona');
            const toJSON = vi.fn(() => ({ search: 'x' }));
            const toString = vi.fn(() => 'x');

            const destinations: unknown[] = [
                {
                    transactions: {
                        get search() {
                            return getter();
                        },
                    },
                },
                { transactions: { search: 'Mercadona', toJSON } },
                { transactions: { search: 'Mercadona', toString } },
                {
                    get account() {
                        return getter();
                    },
                },
                { account: ACCOUNT, toJSON },
                {
                    newTransaction: {
                        get accountId() {
                            return getter();
                        },
                    },
                },
                { import: { accountId: ACCOUNT, toString } },
            ];

            for (const destination of destinations) {
                expect(resolveDestination(destination)).toEqual({
                    error: expect.any(String),
                });
            }

            expect(getter).not.toHaveBeenCalled();
            expect(toJSON).not.toHaveBeenCalled();
            expect(toString).not.toHaveBeenCalled();
        });

        it('never calls toJSON, toString or valueOf on a value under a key it knows', () => {
            const toJSON = vi.fn(() => ACCOUNT);
            const toString = vi.fn(() => ACCOUNT);
            const valueOf = vi.fn(() => ACCOUNT);
            const printsAsId = () => ({ toJSON, toString, valueOf });
            // A String object prints as an id too, and is still no string.
            const boxed = () =>
                Object.assign(new String(ACCOUNT), {
                    toJSON,
                    toString,
                    valueOf,
                });

            const destinations: unknown[] = [
                { account: printsAsId() },
                { account: boxed() },
                { budget: printsAsId() },
                { transactions: { categoryIds: [printsAsId()] } },
                { transactions: { accountIds: [CATEGORY, boxed()] } },
                { transactions: { labelIds: [boxed()] } },
                { transactions: { categoryTypes: [printsAsId()] } },
                { transactions: { search: printsAsId() } },
                { transactions: { search: boxed() } },
                { transactions: { dateFrom: printsAsId() } },
                { transactions: { creditorName: boxed() } },
                { newTransaction: { accountId: printsAsId() } },
                { import: { accountId: boxed() } },
            ];

            for (const destination of destinations) {
                expect(resolveDestination(destination)).toEqual({
                    error: expect.any(String),
                });
            }

            // A list of real ids that carries its own toJSON/toString is read
            // by index: its methods never run either.
            const ids = Object.assign([CATEGORY], {
                toJSON,
                toString,
                valueOf,
            });

            expect(urlOf({ transactions: { categoryIds: ids } })).toBe(
                `/transactions?category_ids[]=${CATEGORY}`,
            );
            expect(toJSON).not.toHaveBeenCalled();
            expect(toString).not.toHaveBeenCalled();
            expect(valueOf).not.toHaveBeenCalled();
        });
    });

    it.each([
        ['nothing', undefined],
        ['a URL', 'https://evil.test'],
        ['an empty object', {}],
        ['an array', [{ account: ACCOUNT }]],
        ['two destinations', { account: ACCOUNT, budget: BUDGET }],
        ['an unknown destination', { category: CATEGORY }],
        ['an inherited key', { toString: ACCOUNT }],
        ['a numeric id', { account: 42 }],
        ['a name for an id', { budget: 'Ocio' }],
        ['a path in the id', { account: `${ACCOUNT}/../../admin` }],
        ['transactions without filters object', { transactions: CATEGORY }],
        ['an unknown filter', { transactions: { url: '/admin' } }],
        [
            'ids that are not a list',
            { transactions: { categoryIds: CATEGORY } },
        ],
        ['a numeric id in a list', { transactions: { labelIds: [1] } }],
        ['a bad date', { transactions: { dateFrom: '2026-02-30' } }],
        [
            'a date with a time',
            { transactions: { dateTo: '2026-10-01T10:00' } },
        ],
        [
            'dates the wrong way round',
            { transactions: { dateFrom: '2026-10-31', dateTo: '2026-10-01' } },
        ],
        ['a search that is not text', { transactions: { search: 42 } }],
        ['a search too long', { transactions: { search: 'x'.repeat(201) } }],
        [
            'a category type that does not exist',
            { transactions: { categoryTypes: ['savings', 'shopping'] } },
        ],
        [
            'category types that are not a list',
            { transactions: { categoryTypes: 'savings' } },
        ],
        [
            'an unknown cashflow block',
            {
                transactions: {
                    cashflowBlock: 'rent',
                    dateFrom: '2026-11-01',
                    dateTo: '2026-11-30',
                },
            },
        ],
        [
            'a cashflow block without dates',
            { transactions: { cashflowBlock: 'fixed' } },
        ],
        [
            'a cashflow block with only one date',
            {
                transactions: {
                    cashflowBlock: 'variable',
                    dateFrom: '2026-11-01',
                },
            },
        ],
        ['an amount in major units', { transactions: { amountMin: -50.5 } }],
        ['an amount written as text', { transactions: { amountMax: '100' } }],
        [
            'a currency, which amounts here do not need',
            { transactions: { amountMax: 100, currency: 'EUR' } },
        ],
        [
            'amounts the wrong way round',
            { transactions: { amountMin: -100, amountMax: -5000 } },
        ],
        [
            'a creditor name too long',
            { transactions: { creditorName: 'x'.repeat(256) } },
        ],
        ['a debtor name that is not text', { transactions: { debtorName: 7 } }],
        [
            'a category source the page cannot show',
            { transactions: { categorySource: 'manual' } },
        ],
        ['a dialog without its options object', { newTransaction: ACCOUNT }],
        ['a dialog given null', { import: null }],
        ['a name for an account id', { newTransaction: { accountId: 'Cash' } }],
        ['a numeric account id', { import: { accountId: 7 } }],
        ['a null account id', { import: { accountId: null } }],
        [
            'an option a dialog does not take',
            { newTransaction: { accountId: ACCOUNT, amount: 1000 } },
        ],
        ['an account list', { import: { accountIds: [ACCOUNT] } }],
    ])('refuses %s, with a warning and no throw', (_name, destination) => {
        expect(openInClick(destination)).toBe(false);
        expect(router.visit).not.toHaveBeenCalled();
        expect(console.warn).toHaveBeenCalledWith(
            expect.stringContaining('wm.open('),
        );
    });
});
