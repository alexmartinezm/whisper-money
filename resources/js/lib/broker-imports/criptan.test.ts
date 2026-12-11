import { readBrokerImport } from '@/lib/broker-imports/broker-import';
import { withRememberedAccounts } from '@/lib/broker-imports/broker-memory';
import {
    criptanDays,
    criptanHoldings,
    parseCriptan,
    unknownMovements,
    type CriptanFile,
} from '@/lib/broker-imports/criptan';
import {
    criptanBalancePayload,
    criptanHoldingsToday,
    criptanOperations,
    criptanToday,
    defaultCriptanPlan,
    fetchCriptanMarketPrices,
    type CriptanImport,
} from '@/lib/broker-imports/criptan-import';
import { runCriptanImport } from '@/lib/broker-imports/criptan-run';
import {
    fixtureFile,
    fixtureGrid,
    testAccount,
} from '@/lib/broker-imports/testing';
import { type BrokerLink } from '@/lib/broker-imports/types';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const { post } = vi.hoisted(() => ({ post: vi.fn() }));

vi.mock('axios', () => ({ default: { post } }));
vi.mock('@/lib/posthog', () => ({ captureEvent: vi.fn() }));
vi.mock('@sentry/react', () => ({ captureException: vi.fn() }));

const TODAY = '2026-06-03';

const HEADER = [
    'id',
    'type',
    'origin',
    'o_amount',
    'destination',
    'd_amount',
    'created',
    'market_price',
];

async function criptanFile(): Promise<CriptanFile> {
    return parseCriptan(await fixtureGrid('criptan.csv'));
}

async function criptanImport(
    overrides: Partial<CriptanImport> = {},
): Promise<CriptanImport> {
    const file = await criptanFile();

    return {
        kind: 'criptan',
        file,
        today: TODAY,
        plan: defaultCriptanPlan(file, []),
        marketPrices: {},
        ...overrides,
    };
}

describe('parseCriptan', () => {
    it('reads every movement, oldest first, with an id that tells a buy from its deposit', async () => {
        const file = await criptanFile();

        expect(file.currency).toBe('EUR');
        expect(file.rows).toHaveLength(17);
        expect(file.rows[0]).toMatchObject({
            date: '2025-01-10',
            kind: 'crypto_in',
            destination: 'BTC',
            destinationAmount: 0.01,
            marketPrice: 90000,
        });
        expect(
            file.rows
                .filter((row) => row.externalId.endsWith('-1002'))
                .map((row) => [row.kind, row.externalId]),
        ).toEqual([
            ['fiat_in', 'criptan-fiat-deposit-1002'],
            ['trade', 'criptan-crypto-buy-1002'],
        ]);
    });

    it('tells rewards and moves between Criptan wallets apart from the rest', async () => {
        const kinds = Object.fromEntries(
            (await criptanFile()).rows.map((row) => [row.type, row.kind]),
        );

        expect(kinds).toMatchObject({
            'savings-rewards': 'reward',
            'earn-investment-reward-90': 'reward',
            'EARN_360-REWARD': 'reward',
            'SAVINGS-DAILY-REWARD': 'reward',
            'crypto-receive-reward-friends': 'reward',
            'earn-investment-deposit-90': 'internal',
            'earn-investment-recovery-90': 'internal',
            'EARN_360-DEPOSIT': 'internal',
            'EARN_360-RETURN': 'internal',
            'savings-transfer': 'internal',
            'from-custody-to-savings': 'internal',
            'crypto-send': 'crypto_out',
        });
    });

    it('leaves a one-sided crypto movement of an unknown type out instead of guessing', () => {
        const file = parseCriptan([
            HEADER,
            [
                '1',
                'crypto-receive',
                '',
                '',
                'BTC',
                '0.01',
                '2025-01-10T10:00:00Z',
                '90000',
            ],
            [
                '2',
                'staking-payout-v2',
                '',
                '',
                'BTC',
                '0.5',
                '2025-01-11T10:00:00Z',
                '90000',
            ],
            [
                '3',
                'savings-to-custody',
                'BTC',
                '0.01',
                '',
                '',
                '2025-01-12T10:00:00Z',
                '90000',
            ],
        ]);

        expect(file.rows.map((row) => row.kind)).toEqual([
            'crypto_in',
            'unknown',
            'internal',
        ]);
        expect(unknownMovements(file)).toBe(1);
        expect(criptanHoldings(file)).toEqual(new Map([['BTC', 0.01]]));
    });
});

describe('the Criptan ledger', () => {
    it('holds what came in minus what left, wallet moves netting to nothing', async () => {
        expect(criptanHoldings(await criptanFile())).toEqual(
            new Map([
                ['BTC', 0.02343004],
                ['EUR', 200],
            ]),
        );
    });

    it('counts fiat deposits and crypto sent in or out as invested, rewards as gains', async () => {
        const broker = await criptanImport();

        // 900 received in BTC + 1,000 + 500 deposited − 190 sent out.
        expect(criptanToday(broker).investedMinor).toBe(221000);
        // 0.02343004 BTC at the file's last 60,000 + 200 EUR left in cash.
        expect(criptanToday(broker).valueMinor).toBe(140580 + 20000);
    });

    it('counts buys at cost when the file shows no fiat coming in', async () => {
        const file = await criptanFile();
        const withoutFiat: CriptanFile = {
            ...file,
            rows: file.rows.filter((row) => row.kind !== 'fiat_in'),
        };

        const today = criptanDays(withoutFiat, TODAY).at(-1);

        // 900 received + 1,000 and 300 of buys − 190 sent out.
        expect(today?.investedMinor).toBe(201000);
        // The euros the buys spent are not owed: only the BTC is worth anything.
        expect(today?.valueMinor).toBe(140580);
    });

    it('values each past day at the latest price the file gave by then', async () => {
        const days = criptanDays(await criptanFile(), TODAY);

        expect(days[0]).toEqual({
            date: '2025-01-10',
            investedMinor: 90000,
            valueMinor: 90000,
        });
        // The buy day: 0.0199 BTC at 100,000, the euros all spent.
        expect(days.find((day) => day.date === '2025-01-11')).toEqual({
            date: '2025-01-11',
            investedMinor: 190000,
            valueMinor: 199000,
        });
        expect(days.at(-1)?.date).toBe(TODAY);
    });

    it("values today's holdings at the market price when there is one", async () => {
        const broker = await criptanImport({ marketPrices: { BTC: 70000 } });

        expect(criptanToday(broker).valueMinor).toBe(164010 + 20000);
        expect(criptanHoldingsToday(broker)).toEqual([
            {
                asset: 'BTC',
                quantity: 0.02343004,
                price: 70000,
                priceSource: { kind: 'market' },
                valueMinor: 164010,
            },
        ]);
    });

    it("says which day the file's price is from when there is no market price", async () => {
        const [holding] = criptanHoldingsToday(await criptanImport());

        expect(holding.priceSource).toEqual({
            kind: 'file',
            date: '2026-06-01',
        });
    });

    it("writes one balance per day, today's at the value the user typed", async () => {
        const broker = await criptanImport();
        const typed = criptanBalancePayload({
            ...broker,
            plan: { ...broker.plan, currentValue: 123456 },
        });

        expect(typed.at(-1)).toEqual({
            balance_date: TODAY,
            balance: 123456,
            invested_amount: 221000,
        });
        expect(typed.at(-2)?.balance).toBe(160580);
        expect(new Set(typed.map((day) => day.balance_date)).size).toBe(
            typed.length,
        );
    });

    it('lists rewards a month at a time, and leaves wallet moves out', async () => {
        const operations = criptanOperations(await criptanFile());

        expect(
            operations.map((operation) => [
                operation.date,
                operation.kind,
                operation.amountMinor,
            ]),
        ).toEqual([
            ['2026-06-01', 'fiat_in', 50000],
            ['2026-06-01', 'buy', 30000],
            ['2025-07-02', 'reward', 5300],
            ['2025-06-02', 'reward', 200],
            ['2025-02-05', 'crypto_out', -19000],
            ['2025-02-01', 'reward', 95],
            ['2025-01-12', 'reward', 0],
            ['2025-01-11', 'fiat_in', 100000],
            ['2025-01-11', 'buy', 99000],
            ['2025-01-10', 'crypto_in', 90000],
        ]);
    });
});

describe('Criptan market prices', () => {
    it('asks the exchange-rate endpoint for each held crypto asset', async () => {
        // Amounts go both ways in hundredths, whatever the currency: 1,000 BTC
        // are 100000, and at 65,432.10 each they are worth 6,543,210,000
        // hundredths of a euro.
        const fetcher = vi.fn().mockResolvedValue({ amount: 6_543_210_000 });

        const prices = await fetchCriptanMarketPrices(
            await criptanFile(),
            TODAY,
            fetcher,
        );

        expect(prices).toEqual({ BTC: 65432.1 });
        expect(fetcher).toHaveBeenCalledTimes(1);
        expect(fetcher.mock.calls[0][0]).toBe(
            '/api/exchange-rate?from=BTC&to=EUR&amount=100000&date=2026-06-03',
        );
    });

    it("falls back to the file's prices when the rate is missing or the request fails", async () => {
        const file = await criptanFile();

        expect(
            await fetchCriptanMarketPrices(
                file,
                TODAY,
                vi.fn().mockResolvedValue({ amount: null }),
            ),
        ).toEqual({});
        expect(
            await fetchCriptanMarketPrices(
                file,
                TODAY,
                vi.fn().mockRejectedValue(new Error('offline')),
            ),
        ).toEqual({});
    });

    describe('when the drawer reads the file', () => {
        beforeEach(() => {
            vi.stubGlobal(
                'fetch',
                vi.fn().mockResolvedValue({
                    ok: true,
                    json: async () => ({ amount: 7_000_000_000 }),
                }),
            );
        });

        afterEach(() => {
            vi.unstubAllGlobals();
        });

        it("comes with today's prices", async () => {
            const broker = await readBrokerImport(
                fixtureFile('criptan.csv'),
                [],
                null,
                async () => [],
                TODAY,
            );

            expect(broker).toMatchObject({
                kind: 'criptan',
                marketPrices: { BTC: 70000 },
                plan: { portfolio: { kind: 'create' }, currentValue: null },
            });
        });
    });
});

describe('runCriptanImport', () => {
    beforeEach(() => {
        post.mockReset();
    });

    it('makes the Criptan investment account and writes its daily balances, with no transactions', async () => {
        post.mockImplementation(async (url: string) =>
            url.includes('/balances')
                ? { data: { written: 1 } }
                : {
                      data: {
                          id: 'criptan-1',
                          name: 'Criptan',
                          type: 'investment',
                          currency_code: 'EUR',
                      },
                  },
        );
        const onAccountCreated = vi.fn();
        const broker = await criptanImport();

        const result = await runCriptanImport(broker, {
            rows: [],
            accounts: [],
            categories: [],
            banks: [],
            automationRules: [],
            onAccountCreated,
        });

        expect(post.mock.calls[0][1]).toEqual({
            name: 'Criptan',
            type: 'investment',
            currency_code: 'EUR',
        });
        expect(onAccountCreated).toHaveBeenCalledWith(
            'portfolio',
            expect.objectContaining({ id: 'criptan-1' }),
        );
        expect(result.outcome.successCount).toBe(0);
        expect(post).toHaveBeenCalledTimes(2);
        expect(post.mock.calls[1][0]).toContain('criptan-1');
        expect(post.mock.calls[1][1]).toEqual({
            balances: criptanBalancePayload(broker),
        });
        expect(result.balancesFailed).toBe(false);
        expect(result.accounts.portfolio?.id).toBe('criptan-1');
    });

    it('sends no balances to an account connected to a bank, and says they are missing', async () => {
        const connected = testAccount({
            id: 'connected',
            name: 'Criptan',
            type: 'investment',
            banking_connection_id: 'connection-1',
        });
        const broker = await criptanImport({
            plan: {
                portfolio: { kind: 'existing', accountId: connected.id },
                currentValue: null,
            },
        });

        const result = await runCriptanImport(broker, {
            rows: [],
            accounts: [connected],
            categories: [],
            banks: [],
            automationRules: [],
        });

        expect(post).not.toHaveBeenCalled();
        expect(result.balancesFailed).toBe(true);
        expect(result.accounts.portfolio?.id).toBe('connected');
    });

    it('goes to the Criptan account the user already has', async () => {
        const account = testAccount({
            id: 'mine',
            name: 'Criptan',
            type: 'investment',
        });

        expect(
            defaultCriptanPlan(await criptanFile(), [account]).portfolio,
        ).toEqual({
            kind: 'existing',
            accountId: 'mine',
        });
    });
});

describe('the Criptan file only goes to an account in its currency', () => {
    const dollars = testAccount({
        id: 'usd',
        name: 'Criptan',
        type: 'investment',
        currency_code: 'USD',
    });

    it('never picks an investment account kept in another currency by default', async () => {
        expect(
            defaultCriptanPlan(await criptanFile(), [dollars]).portfolio,
        ).toEqual({ kind: 'create' });
    });

    it('never remembers one either', async () => {
        const link: BrokerLink = {
            accountId: dollars.id,
            config: {
                broker: 'criptan',
                lastImportedAt: '2026-05-01T10:00:00.000Z',
            },
        };

        const broker = withRememberedAccounts(
            await criptanImport(),
            [link],
            [dollars],
            null,
        );

        expect(broker.memory ?? null).toBeNull();
        expect(broker.plan).toMatchObject({ portfolio: { kind: 'create' } });
    });

    it('remembers the account of last time when it is in the file’s currency', async () => {
        const euros = { ...dollars, id: 'eur', currency_code: 'EUR' };

        const broker = withRememberedAccounts(
            await criptanImport(),
            [
                {
                    accountId: euros.id,
                    config: {
                        broker: 'criptan',
                        lastImportedAt: '2026-05-01T10:00:00.000Z',
                    },
                },
            ],
            [euros],
            null,
        );

        expect(broker.plan).toMatchObject({
            portfolio: { kind: 'existing', accountId: 'eur' },
        });
    });
});
