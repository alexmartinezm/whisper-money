import {
    brokerBank,
    cashAccountOptions,
    isBankConnected,
    portfolioAccountOptions,
    writeBalanceSeries,
} from '@/lib/broker-imports/broker-accounts';
import { testAccount } from '@/lib/broker-imports/testing';
import { isTradeRepublicBank } from '@/lib/broker-imports/trade-republic-import';
import { type Account } from '@/types/account';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const { post, captureException } = vi.hoisted(() => ({
    post: vi.fn(),
    captureException: vi.fn(),
}));

vi.mock('axios', () => ({ default: { post } }));
// A refused balance series is reported whatever its status, so nothing here
// asks whether the error came from axios.
vi.mock('@sentry/react', () => ({ captureException }));

const tradeRepublicBank = {
    id: 'bank-tr',
    user_id: null,
    name: 'Trade Republic',
    logo: null,
};

function account(id: string, changes: Partial<Account> = {}): Account {
    return testAccount({ id, name: id, ...changes });
}

const BALANCES = [{ balance_date: '2026-03-02', balance: 100 }];

describe('the accounts a broker file can go to', () => {
    const euros = account('euros');
    const dollars = account('dollars', { currency_code: 'USD' });
    const eurosInvested = account('euros-invested', { type: 'investment' });
    const dollarsInvested = account('dollars-invested', {
        type: 'investment',
        currency_code: 'USD',
    });
    const all = [euros, dollars, eurosInvested, dollarsInvested];

    it("offers only the accounts kept in the file's currency", () => {
        expect(cashAccountOptions(all, 'EUR')).toContain(euros);
        expect(cashAccountOptions(all, 'EUR')).not.toContain(dollars);
        expect(portfolioAccountOptions(all, 'EUR')).toEqual([eurosInvested]);
    });

    it('never offers an account connected to a bank or a provider for the portfolio', () => {
        const connectedInvested = account('connected-invested', {
            type: 'investment',
            banking_connection_id: 'connection-1',
        });

        expect(
            portfolioAccountOptions([eurosInvested, connectedInvested], 'EUR'),
        ).toEqual([eurosInvested]);
    });

    it('offers no account at all to a euro file when every one is in dollars', () => {
        expect(cashAccountOptions([dollars, dollarsInvested], 'EUR')).toEqual(
            [],
        );
        expect(
            portfolioAccountOptions([dollars, dollarsInvested], 'EUR'),
        ).toEqual([]);
    });
});

describe('writeBalanceSeries', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        vi.spyOn(console, 'error').mockImplementation(() => {});
    });

    it("writes every account's series even when an earlier one fails, and reports the failure", async () => {
        post.mockImplementation(async (url: string) => {
            if (url.includes('cash')) {
                throw Object.assign(new Error('Server said no'), {
                    response: { status: 422 },
                });
            }

            return { data: { written: 1 } };
        });

        const written = await writeBalanceSeries('trade_republic', [
            {
                role: 'cash',
                account: account('cash', { banking_connection_id: 'c-1' }),
                balances: BALANCES,
            },
            {
                role: 'portfolio',
                account: account('portfolio'),
                balances: BALANCES,
            },
        ]);

        expect(written).toBe(false);
        expect(post.mock.calls.map(([url]) => String(url))).toEqual([
            expect.stringContaining('cash'),
            expect.stringContaining('portfolio'),
        ]);
        // Even a refusal: the import planned the series, so it is our bug.
        expect(captureException).toHaveBeenCalledTimes(1);
        expect(captureException).toHaveBeenCalledWith(expect.any(Error), {
            tags: {
                feature: 'broker_import',
                kind: 'trade_republic',
                stage: 'balances',
                role: 'cash',
            },
            extra: {
                status: 422,
                account_type: 'checking',
                connected: true,
                balances: 1,
            },
        });
    });

    it('sends Sentry a refused request without the balances it carried', async () => {
        const failure = Object.assign(
            new Error('Request failed with status code 422'),
            {
                isAxiosError: true,
                config: { data: JSON.stringify({ balances: BALANCES }) },
                request: {},
                response: { status: 422, data: { message: 'Invalid' } },
            },
        );
        post.mockRejectedValue(failure);

        await writeBalanceSeries('myinvestor_securities', [
            {
                role: 'portfolio',
                account: account('portfolio', { type: 'investment' }),
                balances: BALANCES,
            },
        ]);

        const [reported, context] = captureException.mock.calls[0];

        expect(reported).not.toBe(failure);
        expect(reported).toBeInstanceOf(Error);
        expect(reported.message).toBe('Request failed with status code 422');
        expect(Object.keys(reported)).not.toContain('config');
        expect(JSON.stringify([reported, context])).not.toContain('2026-03-02');
        expect(context.extra).toEqual({
            status: 422,
            account_type: 'investment',
            connected: false,
            balances: 1,
        });
    });

    it('logs only the message of a refused series, never the balances it sent', async () => {
        const failure = Object.assign(new Error('Server said no'), {
            config: { data: JSON.stringify({ balances: BALANCES }) },
        });
        post.mockRejectedValue(failure);

        await writeBalanceSeries('trade_republic', [
            { role: 'cash', account: account('cash'), balances: BALANCES },
        ]);

        expect(console.error).toHaveBeenCalledWith(
            'Failed to import broker balances:',
            'Server said no',
        );
        expect(vi.mocked(console.error).mock.calls.flat()).not.toContain(
            failure,
        );
    });

    it('is true when every series was written', async () => {
        post.mockResolvedValue({ data: { written: 1 } });

        expect(
            await writeBalanceSeries('trade_republic', [
                { role: 'cash', account: account('cash'), balances: BALANCES },
                {
                    role: 'portfolio',
                    account: account('portfolio'),
                    balances: BALANCES,
                },
            ]),
        ).toBe(true);
        expect(captureException).not.toHaveBeenCalled();
    });
});

describe('isBankConnected', () => {
    it('is true only for an account with a banking connection', () => {
        expect(
            isBankConnected(account('a', { banking_connection_id: 'c-1' })),
        ).toBe(true);
        // A manual account later linked to a bank connection is the sync's too.
        expect(
            isBankConnected(
                account('a', {
                    banking_connection_id: 'c-1',
                    linked_at: '2026-01-01T00:00:00Z',
                }),
            ),
        ).toBe(true);
        expect(isBankConnected(account('a'))).toBe(false);
        expect(isBankConnected(undefined)).toBe(false);
    });
});

describe('brokerBank', () => {
    it("prefers the banks list, else finds the broker's bank on an account", () => {
        const fromList = { ...tradeRepublicBank, id: 'bank-listed' };
        const connected = account('tr', { bank: tradeRepublicBank });

        expect(
            brokerBank([fromList], [connected], isTradeRepublicBank)?.id,
        ).toBe('bank-listed');
        expect(brokerBank([], [connected], isTradeRepublicBank)?.id).toBe(
            'bank-tr',
        );
        expect(brokerBank([], [account('other')], isTradeRepublicBank)).toBe(
            null,
        );
    });
});
