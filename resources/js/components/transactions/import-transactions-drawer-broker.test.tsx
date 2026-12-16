import { fixtureFile, testAccount } from '@/lib/broker-imports/testing';
import type { BrokerLink } from '@/lib/broker-imports/types';
import type { Account } from '@/types/account';
import {
    act,
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import { toast } from 'sonner';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ImportTransactionsDrawer } from './import-transactions-drawer';

const {
    create,
    checkDuplicates,
    post,
    fetchColumnSuggestions,
    loadBrokerLinks,
    saveBrokerLink,
    ordersCheck,
} = vi.hoisted(() => ({
    create: vi.fn(),
    checkDuplicates: vi.fn(),
    post: vi.fn(),
    fetchColumnSuggestions: vi.fn(async () => null),
    loadBrokerLinks: vi.fn(),
    saveBrokerLink: vi.fn(),
    ordersCheck: vi.fn(),
}));

// The real check, behind a mock so one test can hold a file's check back.
vi.mock('@/lib/broker-imports/myinvestor-orders', async (importOriginal) => {
    const actual =
        await importOriginal<
            typeof import('@/lib/broker-imports/myinvestor-orders')
        >();

    return {
        ...actual,
        isMyInvestorOrdersFile: ordersCheck.mockImplementation(
            actual.isMyInvestorOrdersFile,
        ),
    };
});

// A broker file is read in the browser and never described to the AI: the
// suggestion is on here so a request for one would be seen.
vi.mock('@/lib/ai-import-mapping', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/lib/ai-import-mapping')>()),
    fetchColumnSuggestions,
}));

vi.mock('@/services/transaction-sync', () => ({
    transactionSyncService: { create, checkDuplicates },
}));

vi.mock('@/lib/import-config-storage', () => ({
    loadImportConfig: vi.fn(async () => null),
    saveImportConfig: vi.fn(),
    loadBrokerLinks,
    saveBrokerLink,
}));

vi.mock('sonner', () => ({
    toast: { success: vi.fn(), warning: vi.fn(), error: vi.fn() },
}));

vi.mock('@/contexts/privacy-mode-context', () => ({
    usePrivacyMode: () => ({ isPrivacyModeEnabled: false }),
}));

// The preview's "latest transactions" band and the overlap notice are not what
// these tests are about, so their requests are left hanging.
vi.mock('axios', () => ({
    default: { get: () => new Promise(() => {}), post },
}));

vi.mock('@inertiajs/react', () => ({
    router: { visit: vi.fn() },
    usePage: () => ({
        props: {
            locale: 'en',
            currencies: { accounts: [{ code: 'EUR' }] },
            aiImportMappingEnabled: true,
        },
    }),
}));

const checking = testAccount({
    id: 'checking-1',
    name: 'Everyday',
    bank: { id: 'bank-bbva', user_id: null, name: 'BBVA', logo: null },
});

function renderDrawer(accounts: Account[]) {
    render(
        <ImportTransactionsDrawer
            open
            onOpenChange={vi.fn()}
            accounts={accounts}
            banks={[
                {
                    id: 'bank-tr',
                    user_id: null,
                    name: 'Trade Republic',
                    logo: null,
                },
            ]}
        />,
    );
}

function upload(name: string, file: File = fixtureFile(name)) {
    const input = document.querySelector(
        'input[type="file"]',
    ) as HTMLInputElement;

    fireEvent.change(input, { target: { files: [file] } });
}

/**
 * Confirms a file that only brings a portfolio's history and waits for its
 * one balances request. The accounts it made, as [name, type].
 */
async function importPortfolioHistory(): Promise<unknown[][]> {
    fireEvent.click(screen.getByRole('button', { name: 'Preview' }));
    fireEvent.click(
        await screen.findByRole('button', {
            name: 'Import portfolio history',
        }),
    );

    await waitFor(() =>
        expect(
            post.mock.calls.filter(([url]) =>
                String(url).includes('/balances'),
            ),
        ).toHaveLength(1),
    );

    return post.mock.calls
        .filter(([url]) => String(url).includes('/settings/accounts'))
        .map(([, body]) => [body.name, body.type]);
}

async function reachTradeRepublicStep(accounts: Account[]) {
    renderDrawer(accounts);

    fireEvent.click(
        await screen.findByText("Upload the file and we'll create it"),
    );
    upload('trade-republic-sample.csv');

    expect(
        await screen.findByText('This is a Trade Republic export'),
    ).not.toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Next' }));

    await screen.findByText('Trade Republic accounts');
}

/** Picks the only account on the first step, then the Trade Republic file, and goes on. */
async function pickAccountAndTradeRepublicFile(accounts: Account[]) {
    renderDrawer(accounts);

    fireEvent.click(await screen.findByRole('radio'));
    fireEvent.click(screen.getByRole('button', { name: 'Next' }));
    upload('trade-republic-sample.csv');
    await screen.findByText('This is a Trade Republic export');
    fireEvent.click(screen.getByRole('button', { name: 'Next' }));
}

describe('ImportTransactionsDrawer with broker imports on', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        loadBrokerLinks.mockResolvedValue([]);
        checkDuplicates.mockImplementation(async (_id, rows: unknown[]) =>
            rows.map(() => false),
        );
        create.mockImplementation(async (row: { description: string }) => ({
            id: row.description,
        }));
        let created = 0;
        post.mockImplementation(
            async (url: string, body: { name?: string; type?: string }) => {
                if (url.includes('/balances')) {
                    return { data: { written: 1 } };
                }

                created++;

                return {
                    data: {
                        id: `new-${created}`,
                        name: body.name,
                        type: body.type,
                        currency_code: 'EUR',
                    },
                };
            },
        );
    });

    it('offers a way on without an account below the list', async () => {
        renderDrawer([checking]);

        expect(
            await screen.findByText(
                'Coming from Trade Republic or MyInvestor without an account yet?',
            ),
        ).not.toBeNull();
    });

    it('offers that way instead of the dead end when there are no accounts', async () => {
        renderDrawer([]);

        expect(
            await screen.findByText("Upload the file and we'll create it"),
        ).not.toBeNull();
        expect(
            screen.queryByText(
                'No accounts found. Please create an account first.',
            ),
        ).toBeNull();
    });

    it('describes a Trade Republic file and skips the column mapping', async () => {
        await reachTradeRepublicStep([]);

        expect(screen.getByText('Cash balance today')).not.toBeNull();
        expect(screen.queryByText('Map Columns')).toBeNull();
    });

    it('sends a file that is no broker export back to the account step when none was picked', async () => {
        renderDrawer([checking]);

        fireEvent.click(
            await screen.findByText("Upload the file and we'll create it"),
        );
        upload(
            'bank.csv',
            new File(['Date,Amount\n2026-01-01,10\n'], 'bank.csv'),
        );

        expect(
            await screen.findByText(/Pick the account this file belongs to/),
        ).not.toBeNull();
        expect(screen.getByRole('radio')).not.toBeNull();
    });

    it('asks to create an account first when a non-broker file comes with none to pick', async () => {
        renderDrawer([]);

        fireEvent.click(
            await screen.findByText("Upload the file and we'll create it"),
        );
        upload(
            'bank.csv',
            new File(['Date,Amount\n2026-01-01,10\n'], 'bank.csv'),
        );

        expect(
            await screen.findByText(/Create the account this file belongs to/),
        ).not.toBeNull();
    });

    it('asks the AI nothing about a broker file', async () => {
        renderDrawer([checking]);

        fireEvent.click(await screen.findByRole('radio'));
        fireEvent.click(screen.getByRole('button', { name: 'Next' }));
        upload('trade-republic-sample.csv');
        await screen.findByText('This is a Trade Republic export');

        expect(fetchColumnSuggestions).not.toHaveBeenCalled();
    });

    // The control for the test above: the same account with a file no broker
    // wrote does ask.
    it('asks the AI about a file that goes through the column mapping', async () => {
        renderDrawer([checking]);

        fireEvent.click(await screen.findByRole('radio'));
        fireEvent.click(screen.getByRole('button', { name: 'Next' }));
        upload(
            'bank.csv',
            new File(
                [
                    'Date,Description,Amount\n2026-01-01,Coffee,-4.50\n2026-01-02,Rent,-900\n',
                ],
                'bank.csv',
            ),
        );

        await waitFor(() =>
            expect(fetchColumnSuggestions).toHaveBeenCalledTimes(1),
        );
    });

    it('warns when the cash goes to an account at another bank', async () => {
        await pickAccountAndTradeRepublicFile([checking]);

        expect(await screen.findByText(/which is at BBVA/)).not.toBeNull();
    });

    it('creates both accounts on confirm and imports the movements with their ids and balances', async () => {
        await reachTradeRepublicStep([]);

        // Picking "create" only happens on confirm: nothing is posted yet.
        expect(post).not.toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'Preview' }));

        // Nothing to compare against before the account exists.
        expect(await screen.findByText('Cash today')).not.toBeNull();
        expect(checkDuplicates).not.toHaveBeenCalled();

        fireEvent.click(
            await screen.findByRole('button', {
                name: 'Import 22 Transactions',
            }),
        );

        await waitFor(() => expect(create).toHaveBeenCalledTimes(22));

        expect(
            post.mock.calls
                .filter(([url]) => String(url).includes('/settings/accounts'))
                .map(([, body]) => body.name),
        ).toEqual(['Trade Republic', 'Trade Republic · Portfolio']);
        expect(
            create.mock.calls.every(
                ([row]) =>
                    row.account_id === 'new-1' &&
                    typeof row.external_transaction_id === 'string',
            ),
        ).toBe(true);

        await waitFor(() =>
            expect(
                post.mock.calls.filter(([url]) =>
                    String(url).includes('/balances'),
                ),
            ).toHaveLength(2),
        );
    });

    it('flags the movements an existing account already holds', async () => {
        checkDuplicates.mockImplementation(async (_id, rows: unknown[]) =>
            rows.map(() => true),
        );
        const tradeRepublicCash: Account = {
            ...checking,
            id: 'tr-cash',
            name: 'Trade Republic',
            bank: {
                id: 'bank-tr',
                user_id: null,
                name: 'Trade Republic',
                logo: null,
            },
        };

        await reachTradeRepublicStep([tradeRepublicCash]);
        fireEvent.click(screen.getByRole('button', { name: 'Preview' }));

        expect(
            await screen.findByText(
                'All transactions appear to be duplicates. No new transactions will be imported.',
            ),
        ).not.toBeNull();

        const [accountId, rows] = checkDuplicates.mock.calls[0];

        expect(accountId).toBe('tr-cash');
        expect(
            (rows as { external_id?: string }[]).every(
                (row) => row.external_id,
            ),
        ).toBe(true);
        expect(
            within(document.body)
                .getByRole('button', { name: /Import 0 Transactions/ })
                .hasAttribute('disabled'),
        ).toBe(true);
    });

    it('imports only the portfolio when the cash account is connected to the bank', async () => {
        const connectedCash: Account = {
            ...checking,
            id: 'tr-connected',
            name: 'Trade Republic',
            bank: {
                id: 'bank-tr',
                user_id: null,
                name: 'Trade Republic',
                logo: null,
            },
            banking_connection_id: 'connection-1',
        };

        await reachTradeRepublicStep([connectedCash]);

        expect(
            screen.getByText(/so only the portfolio will be imported/),
        ).not.toBeNull();
        // The sync owns the balance: nothing to type.
        expect(screen.queryByText('Cash balance today')).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'Preview' }));
        fireEvent.click(
            await screen.findByRole('button', {
                name: 'Import portfolio history',
            }),
        );

        await waitFor(() =>
            expect(
                post.mock.calls
                    .map(([url]) => String(url))
                    .filter((url) => url.includes('/balances')),
            ).toEqual([expect.stringContaining('new-1')]),
        );
        expect(
            post.mock.calls
                .filter(([url]) => String(url).includes('/settings/accounts'))
                .map(([, body]) => body.name),
        ).toEqual(['Trade Republic · Portfolio']);
        expect(create).not.toHaveBeenCalled();
        expect(checkDuplicates).not.toHaveBeenCalled();
    });

    it('plans new accounts for a euro file when the Trade Republic accounts are in dollars', async () => {
        const tradeRepublicBank = {
            id: 'bank-tr',
            user_id: null,
            name: 'Trade Republic',
            logo: null,
        };

        await reachTradeRepublicStep([
            testAccount({
                id: 'tr-cash-usd',
                name: 'Trade Republic',
                bank: tradeRepublicBank,
                currency_code: 'USD',
            }),
            testAccount({
                id: 'tr-portfolio-usd',
                name: 'Trade Republic · Portfolio',
                type: 'investment',
                bank: tradeRepublicBank,
                currency_code: 'USD',
            }),
        ]);

        expect(
            screen.getAllByRole('combobox').map((select) => select.textContent),
        ).toEqual([
            'Create “Trade Republic” · Checking',
            'Create “Trade Republic · Portfolio” · Investment',
        ]);
    });

    it('does not send the cash to a dollar account picked on the first step', async () => {
        await pickAccountAndTradeRepublicFile([
            testAccount({ id: 'usd', currency_code: 'USD' }),
        ]);
        await screen.findByText('Trade Republic accounts');

        expect(screen.getAllByRole('combobox')[0].textContent).toBe(
            'Create “Trade Republic” · Checking',
        );
    });

    it('reuses the accounts a partial import made when the same file is picked again', async () => {
        create.mockImplementationOnce(async () => {
            throw new Error('Server said no');
        });
        vi.spyOn(console, 'error').mockImplementation(() => {});

        await reachTradeRepublicStep([]);
        fireEvent.click(screen.getByRole('button', { name: 'Preview' }));
        fireEvent.click(
            await screen.findByRole('button', {
                name: 'Import 22 Transactions',
            }),
        );
        await waitFor(() => expect(toast.warning).toHaveBeenCalled());

        // Back to the upload step, and the same file once more.
        fireEvent.click(screen.getByRole('button', { name: 'Back' }));
        await screen.findByText('Trade Republic accounts');
        fireEvent.click(screen.getByRole('button', { name: 'Back' }));
        const picked = await screen.findByText('trade-republic-sample.csv');
        fireEvent.click(
            picked.closest('.rounded-lg')!.querySelector('button')!,
        );
        upload('trade-republic-sample.csv');
        await screen.findByText('This is a Trade Republic export');
        fireEvent.click(screen.getByRole('button', { name: 'Next' }));
        await screen.findByText('Trade Republic accounts');

        expect(
            screen.getAllByRole('combobox').map((select) => select.textContent),
        ).toEqual([
            'Trade Republic · Trade Republic',
            'Trade Republic · Portfolio · Trade Republic',
        ]);
        expect(
            post.mock.calls.filter(([url]) =>
                String(url).includes('/settings/accounts'),
            ),
        ).toHaveLength(2);
    });

    describe('a broker read that lands late', () => {
        function deferredLinks() {
            let settle: {
                resolve: (links: BrokerLink[]) => void;
                reject: (error: Error) => void;
            } = { resolve: () => {}, reject: () => {} };
            loadBrokerLinks.mockImplementationOnce(
                () =>
                    new Promise<BrokerLink[]>((resolve, reject) => {
                        settle = { resolve, reject };
                    }),
            );

            return () => settle;
        }

        it('is dropped once the drawer has closed', async () => {
            const links = deferredLinks();
            const drawer = (open: boolean) => (
                <ImportTransactionsDrawer
                    open={open}
                    onOpenChange={vi.fn()}
                    accounts={[checking]}
                />
            );
            const { rerender } = render(drawer(true));

            fireEvent.click(await screen.findByRole('radio'));
            fireEvent.click(screen.getByRole('button', { name: 'Next' }));
            upload('trade-republic-sample.csv');
            await waitFor(() => expect(loadBrokerLinks).toHaveBeenCalled());

            rerender(drawer(false));
            await act(async () => links().resolve([]));
            rerender(drawer(true));

            fireEvent.click(await screen.findByRole('radio'));
            fireEvent.click(screen.getByRole('button', { name: 'Next' }));

            expect(await screen.findByText('Browse Files')).not.toBeNull();
            expect(
                screen.queryByText('This is a Trade Republic export'),
            ).toBeNull();
        });

        it('that failed does not send its file anywhere once another was picked', async () => {
            vi.spyOn(console, 'warn').mockImplementation(() => {});
            const links = deferredLinks();
            renderDrawer([]);

            fireEvent.click(
                await screen.findByText("Upload the file and we'll create it"),
            );
            upload('trade-republic-sample.csv');
            await waitFor(() => expect(loadBrokerLinks).toHaveBeenCalled());

            upload('myinvestor-cash.xlsx');
            await screen.findByText(
                'This is a MyInvestor current-account export',
            );
            await act(async () => links().reject(new Error('Offline')));

            expect(
                screen.getByText('This is a MyInvestor current-account export'),
            ).not.toBeNull();
            expect(
                screen.getByText(
                    /^\d+ transactions, .+ you'll choose the account next\.$/,
                ),
            ).not.toBeNull();
            expect(
                screen.queryByText(/can be imported without an account/),
            ).toBeNull();
        });

        it('whose orders check ends after another file was picked leaves that file alone', async () => {
            let settle: (isOrdersList: boolean) => void = () => {};
            ordersCheck.mockImplementationOnce(
                () =>
                    new Promise<boolean>((resolve) => {
                        settle = resolve;
                    }),
            );
            renderDrawer([]);

            fireEvent.click(
                await screen.findByText("Upload the file and we'll create it"),
            );
            upload(
                'bank.csv',
                new File(['Date,Amount\n2026-01-01,10\n'], 'bank.csv'),
            );
            await waitFor(() => expect(ordersCheck).toHaveBeenCalled());

            upload('trade-republic-sample.csv');
            await screen.findByText('This is a Trade Republic export');
            await act(async () => settle(false));

            expect(
                screen.getByText('This is a Trade Republic export'),
            ).not.toBeNull();
            expect(
                screen.queryByText(/can be imported without an account/),
            ).toBeNull();
        });
    });

    describe('a file kept in another currency than the account picked', () => {
        const notice = /kept in USD and this file is in EUR/;

        it('says the movements go to another account', async () => {
            renderDrawer([testAccount({ id: 'usd', currency_code: 'USD' })]);

            fireEvent.click(await screen.findByRole('radio'));
            fireEvent.click(screen.getByRole('button', { name: 'Next' }));
            upload('trade-republic-sample.csv');
            await screen.findByText('This is a Trade Republic export');

            expect(screen.getByText(notice).textContent).toContain(
                'so its transactions go to another account',
            );
            expect(
                screen.getByText(
                    /^\d+ transactions, .+ you'll choose the accounts next\.$/,
                ),
            ).not.toBeNull();
        });

        it('says nothing when the account is in the file’s currency', async () => {
            renderDrawer([checking]);

            fireEvent.click(await screen.findByRole('radio'));
            fireEvent.click(screen.getByRole('button', { name: 'Next' }));
            upload('trade-republic-sample.csv');
            await screen.findByText('This is a Trade Republic export');

            expect(screen.queryByText(notice)).toBeNull();
        });
    });

    describe('remembering the import', () => {
        const renamedCash: Account = {
            ...checking,
            id: 'cash',
            name: 'Spending',
            bank: null,
        };
        const renamedPortfolio: Account = {
            ...checking,
            id: 'portfolio',
            name: 'My ETFs',
            bank: null,
            type: 'investment',
        };

        it('remembers the accounts it made on the cash account', async () => {
            await reachTradeRepublicStep([]);

            fireEvent.click(screen.getByRole('button', { name: 'Preview' }));
            fireEvent.click(
                await screen.findByRole('button', {
                    name: 'Import 22 Transactions',
                }),
            );

            await waitFor(() => expect(saveBrokerLink).toHaveBeenCalled());
            expect(saveBrokerLink).toHaveBeenCalledWith(
                'new-1',
                expect.objectContaining({
                    broker: 'trade_republic',
                    portfolioAccountId: 'new-2',
                }),
            );
        });

        it('shows the accounts of last time, with a way to change them', async () => {
            loadBrokerLinks.mockResolvedValue([
                {
                    accountId: renamedCash.id,
                    config: {
                        broker: 'trade_republic',
                        portfolioAccountId: renamedPortfolio.id,
                        lastImportedAt: '2026-02-01T10:00:00.000Z',
                        lastValueMinor: 130_000,
                        lastValueDate: '2026-02-01',
                        lastInvestedMinor: 100_000,
                    },
                },
            ]);

            await reachTradeRepublicStep([renamedCash, renamedPortfolio]);

            expect(screen.getByText('Last import: Feb 1, 2026')).not.toBeNull();
            expect(screen.getByText('Spending')).not.toBeNull();
            expect(screen.getByText('My ETFs')).not.toBeNull();
            expect(screen.getByText(/Last time you entered/)).not.toBeNull();
            expect(screen.getByText('since last time')).not.toBeNull();
            expect(screen.queryByRole('combobox')).toBeNull();
            // Both accounts exist: what the import overwrites is still told.
            expect(
                screen.getAllByText(/Its daily balances from .* are replaced/),
            ).toHaveLength(2);

            fireEvent.click(screen.getByRole('button', { name: 'Change' }));

            expect(screen.queryByText(/Last import:/)).toBeNull();
            expect(screen.getAllByRole('combobox')).toHaveLength(2);
        });
    });

    describe('MyInvestor', () => {
        async function reachMyInvestorStep(
            fixture: string,
            notice: string,
            heading: string,
            accounts: Account[] = [],
        ) {
            renderDrawer(accounts);

            fireEvent.click(
                await screen.findByText("Upload the file and we'll create it"),
            );
            upload(fixture);

            expect(await screen.findByText(notice)).not.toBeNull();

            fireEvent.click(screen.getByRole('button', { name: 'Next' }));

            await screen.findByText(heading);
        }

        it('imports the current-account xlsx into a new savings account named by its number, balance from the file', async () => {
            await reachMyInvestorStep(
                'myinvestor-cash.xlsx',
                'This is a MyInvestor current-account export',
                'MyInvestor current account',
            );

            // The account number tells this account from the user's others.
            expect(screen.getByText('Current account ··0001')).not.toBeNull();
            // The file says the balance: nothing to type.
            expect(document.querySelector('#broker-cash-balance')).toBeNull();
            expect(screen.getByText(/The file's last balance/)).not.toBeNull();

            fireEvent.click(screen.getByRole('button', { name: 'Preview' }));
            fireEvent.click(
                await screen.findByRole('button', {
                    name: 'Import 5 Transactions',
                }),
            );

            await waitFor(() => expect(create).toHaveBeenCalledTimes(5));
            expect(
                post.mock.calls
                    .filter(([url]) =>
                        String(url).includes('/settings/accounts'),
                    )
                    .map(([, body]) => [body.name, body.type]),
            ).toEqual([['MyInvestor ··0001', 'savings']]);
            await waitFor(() =>
                expect(
                    post.mock.calls.filter(([url]) =>
                        String(url).includes('/balances'),
                    ),
                ).toHaveLength(1),
            );
        });

        it('names a current account still encrypted on the device as encrypted, never by its ciphertext', async () => {
            const ciphertext = 'gB7xQ2v9Lk3e+Zp0Yw==';
            const encrypted: Account = {
                ...checking,
                id: 'mi-encrypted',
                name: ciphertext,
                name_iv: 'iv-1',
                encrypted: true,
                bank: null,
                type: 'savings',
            };
            loadBrokerLinks.mockResolvedValue([
                {
                    accountId: encrypted.id,
                    config: {
                        broker: 'myinvestor_cash',
                        accountNumber: '0000000001',
                        lastImportedAt: '2026-02-01T10:00:00.000Z',
                    },
                },
            ]);

            await reachMyInvestorStep(
                'myinvestor-cash.xlsx',
                'This is a MyInvestor current-account export',
                'MyInvestor current account',
                [encrypted],
            );

            expect(screen.getByText('Last import: Feb 1, 2026')).not.toBeNull();
            expect(screen.getByText('Encrypted account')).not.toBeNull();
            expect(document.body.textContent).not.toContain(ciphertext);
        });

        it('has nothing to import into a current account connected to the bank', async () => {
            const connected: Account = {
                ...checking,
                id: 'mi-connected',
                name: 'MyInvestor',
                bank: {
                    id: 'bank-mi',
                    user_id: null,
                    name: 'MyInvestor',
                    logo: null,
                },
                type: 'savings',
                banking_connection_id: 'connection-1',
            };

            await reachMyInvestorStep(
                'myinvestor-cash.xlsx',
                'This is a MyInvestor current-account export',
                'MyInvestor current account',
                [connected],
            );

            expect(
                screen.getByText(/this file has nothing to import into it/),
            ).not.toBeNull();
            expect(
                screen
                    .getByRole('button', { name: 'Preview' })
                    .hasAttribute('disabled'),
            ).toBe(true);
        });

        it('lets the balance be typed when the CSV has none', async () => {
            await reachMyInvestorStep(
                'myinvestor-cash.csv',
                'This is a MyInvestor current-account export',
                'MyInvestor current account',
            );

            expect(
                document.querySelector('#broker-cash-balance'),
            ).not.toBeNull();
        });

        it('writes only the portfolio history for the securities file', async () => {
            await reachMyInvestorStep(
                'myinvestor-salida.xls',
                'MyInvestor securities operations',
                'MyInvestor portfolio',
            );

            expect(
                screen.getByText(/1 pension-plan contribution has no ISIN/),
            ).not.toBeNull();

            expect(await importPortfolioHistory()).toEqual([
                ['MyInvestor · Portfolio', 'investment'],
            ]);
            expect(create).not.toHaveBeenCalled();
            expect(checkDuplicates).not.toHaveBeenCalled();
        });

        it('neither picks nor offers an investment account connected to a provider for the securities', async () => {
            await reachMyInvestorStep(
                'myinvestor-salida.xls',
                'MyInvestor securities operations',
                'MyInvestor portfolio',
                [
                    testAccount({
                        id: 'mi-synced',
                        name: 'Synced funds',
                        type: 'investment',
                        bank: {
                            id: 'bank-mi',
                            user_id: null,
                            name: 'MyInvestor',
                            logo: null,
                        },
                        banking_connection_id: 'connection-1',
                    }),
                ],
            );
            const picker = screen.getByRole('combobox');

            expect(picker.textContent).toBe(
                'Create “MyInvestor · Portfolio” · Investment',
            );

            fireEvent.keyDown(picker, { key: 'Enter' });

            expect(
                screen
                    .getAllByRole('option')
                    .map((option) => option.textContent)
                    .join(),
            ).not.toContain('Synced funds');
        });

        describe("the orders list, which isn't the securities export", () => {
            const warning = /This is MyInvestor's orders list/;

            it('says which file to download instead of asking for an account', async () => {
                renderDrawer([checking]);

                fireEvent.click(
                    await screen.findByText(
                        "Upload the file and we'll create it",
                    ),
                );
                upload('myinvestor-orders.xlsx');

                expect(await screen.findByText(warning)).not.toBeNull();
                // The fork has no guide to link to.
                expect(screen.queryByRole('link')).toBeNull();
                expect(
                    screen.queryByText(/Pick the account this file belongs to/),
                ).toBeNull();
                expect(screen.queryByRole('radio')).toBeNull();
                expect(
                    (
                        screen.getByRole('button', {
                            name: 'Next',
                        }) as HTMLButtonElement
                    ).disabled,
                ).toBe(true);
            });

            it('says so instead of mapping its columns when an account was picked', async () => {
                renderDrawer([checking]);

                fireEvent.click(await screen.findByRole('radio'));
                fireEvent.click(screen.getByRole('button', { name: 'Next' }));
                upload('myinvestor-orders.xlsx');

                expect(await screen.findByText(warning)).not.toBeNull();
                expect(screen.queryByText('Map Columns')).toBeNull();
                expect(
                    (
                        screen.getByRole('button', {
                            name: 'Next',
                        }) as HTMLButtonElement
                    ).disabled,
                ).toBe(true);
            });

            it('drops the file picked before it, so it is not imported instead', async () => {
                renderDrawer([checking]);

                fireEvent.click(await screen.findByRole('radio'));
                fireEvent.click(screen.getByRole('button', { name: 'Next' }));
                upload(
                    'bank.csv',
                    new File(['Date,Amount\n2026-01-01,10\n'], 'bank.csv'),
                );
                const dropzone = (await screen.findByText('bank.csv')).closest(
                    '.border-dashed',
                ) as HTMLElement;

                // With a file picked, another one can still be dropped on it.
                fireEvent.drop(dropzone, {
                    dataTransfer: {
                        files: [fixtureFile('myinvestor-orders.xlsx')],
                    },
                });

                expect(await screen.findByText(warning)).not.toBeNull();
                expect(screen.queryByText('bank.csv')).toBeNull();
                expect(
                    (
                        screen.getByRole('button', {
                            name: 'Next',
                        }) as HTMLButtonElement
                    ).disabled,
                ).toBe(true);
            });
        });

        it('picks the portfolio account of the last import again', async () => {
            const portfolio: Account = {
                ...checking,
                id: 'mi-portfolio',
                name: 'MyInvestor · Portfolio',
                bank: null,
                type: 'investment',
            };

            await reachMyInvestorStep(
                'myinvestor-salida.xls',
                'MyInvestor securities operations',
                'MyInvestor portfolio',
                [checking, portfolio],
            );

            expect(screen.getByRole('combobox').textContent).toContain(
                'MyInvestor · Portfolio',
            );

            fireEvent.click(screen.getByRole('button', { name: 'Preview' }));
            fireEvent.click(
                await screen.findByRole('button', {
                    name: 'Import portfolio history',
                }),
            );

            await waitFor(() =>
                expect(post.mock.calls.map(([url]) => String(url))).toEqual([
                    expect.stringContaining('mi-portfolio'),
                ]),
            );
        });
    });

    describe('Criptan', () => {
        const fetchPrice = vi.fn();

        beforeEach(() => {
            fetchPrice.mockReset().mockResolvedValue({
                ok: true,
                json: async () => ({ amount: 7_000_000_000 }),
            });
            vi.stubGlobal('fetch', fetchPrice);
        });

        afterEach(() => {
            vi.unstubAllGlobals();
        });

        it('takes a file dropped with no account picked to its step and writes the daily balances to a new investment account', async () => {
            renderDrawer([checking]);

            fireEvent.click(
                await screen.findByText("Upload the file and we'll create it"),
            );
            upload('criptan.csv');

            expect(
                await screen.findByText('This is a Criptan movements export'),
            ).not.toBeNull();

            fireEvent.click(screen.getByRole('button', { name: 'Next' }));

            await screen.findByText('Crypto portfolio');
            expect(screen.getByText(/per BTC, today/)).not.toBeNull();

            expect(await importPortfolioHistory()).toEqual([
                ['Criptan', 'investment'],
            ]);
            expect(fetchPrice).toHaveBeenCalledTimes(1);
            expect(String(fetchPrice.mock.calls[0][0])).toMatch(
                /^\/api\/exchange-rate\?from=BTC&to=EUR&amount=100000&date=/,
            );
            expect(create).not.toHaveBeenCalled();
            expect(checkDuplicates).not.toHaveBeenCalled();
        });

        it('says nothing about the currency of an account picked first, since the file has no transactions', async () => {
            renderDrawer([testAccount({ id: 'usd', currency_code: 'USD' })]);

            fireEvent.click(await screen.findByRole('radio'));
            fireEvent.click(screen.getByRole('button', { name: 'Next' }));
            upload('criptan.csv');
            await screen.findByText('This is a Criptan movements export');

            expect(
                screen.queryByText(/kept in USD and this file is in EUR/),
            ).toBeNull();
        });
    });

    describe('MyInvestor fund', () => {
        const ISIN = 'ES0000000009';

        /** The fixture under the name MyInvestor gives the download, which carries the ISIN. */
        function fundFile(): File {
            return new File(
                [fixtureFile('myinvestor-fund.csv')],
                `Plusvalías y minusvalías fondo ${ISIN}.csv`,
            );
        }

        it('takes a file whose name carries an ISIN to its step and writes the daily balances to a new account named after the fund', async () => {
            renderDrawer([checking]);

            fireEvent.click(
                await screen.findByText("Upload the file and we'll create it"),
            );
            upload('myinvestor-fund.csv', fundFile());

            expect(
                await screen.findByText(`MyInvestor fund ${ISIN}`),
            ).not.toBeNull();

            fireEvent.click(screen.getByRole('button', { name: 'Next' }));

            await screen.findByText(`Fund ${ISIN}`);

            expect(await importPortfolioHistory()).toEqual([
                [`MyInvestor · ${ISIN}`, 'investment'],
            ]);
            await waitFor(() => expect(saveBrokerLink).toHaveBeenCalled());
            expect(saveBrokerLink).toHaveBeenCalledWith(
                'new-1',
                expect.objectContaining({
                    broker: 'myinvestor_fund',
                    isin: ISIN,
                }),
            );
            // Only the ISIN leaves the browser, never the rest of the file name.
            expect(
                JSON.stringify([post.mock.calls, saveBrokerLink.mock.calls]),
            ).not.toContain('Plusval');
            expect(create).not.toHaveBeenCalled();
            expect(checkDuplicates).not.toHaveBeenCalled();
        });

        it('says nothing about the currency of an account picked first, since the file has no transactions', async () => {
            renderDrawer([testAccount({ id: 'usd', currency_code: 'USD' })]);

            fireEvent.click(await screen.findByRole('radio'));
            fireEvent.click(screen.getByRole('button', { name: 'Next' }));
            upload('myinvestor-fund.csv', fundFile());
            await screen.findByText(`MyInvestor fund ${ISIN}`);

            expect(
                screen.queryByText(/kept in USD and this file is in EUR/),
            ).toBeNull();
        });
    });
});
