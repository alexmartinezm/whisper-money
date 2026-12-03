import { store as storeAccount } from '@/actions/App/Http/Controllers/Settings/AccountController';
import {
    readBrokerImport,
    runBrokerImport,
    withBrokerCashAccount,
} from '@/lib/broker-imports/broker-import';
import {
    defaultMyInvestorSecuritiesPlan,
    type MyInvestorSecuritiesImport,
} from '@/lib/broker-imports/myinvestor-import';
import { parseMyInvestorSecurities } from '@/lib/broker-imports/myinvestor-securities';
import { reportBrokerImportFailed } from '@/lib/broker-imports/telemetry';
import {
    fixtureFile,
    fixtureGrid,
    testAccount,
} from '@/lib/broker-imports/testing';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const { post, captureEvent, captureException } = vi.hoisted(() => ({
    post: vi.fn(),
    captureEvent: vi.fn(),
    captureException: vi.fn(),
}));

vi.mock('axios', () => ({
    default: { post },
    isAxiosError: (error: unknown) =>
        Boolean((error as { isAxiosError?: boolean } | null)?.isAxiosError),
}));
vi.mock('@/lib/posthog', () => ({ captureEvent }));
vi.mock('@sentry/react', () => ({ captureException }));
vi.mock('@/lib/leave-page', () => ({ isLeavingPage: () => false }));
vi.mock('@/lib/import-config-storage', () => ({
    saveBrokerLink: vi.fn(),
}));

const TODAY = '2026-03-02';

describe('withBrokerCashAccount', () => {
    const euros = testAccount({ id: 'euros' });
    const dollars = testAccount({ id: 'dollars', currency_code: 'USD' });

    async function readTradeRepublic() {
        const broker = await readBrokerImport(
            fixtureFile('trade-republic-sample.csv'),
            [euros, dollars],
            null,
            async () => [],
            TODAY,
        );

        if (broker?.kind !== 'trade_republic') {
            throw new Error('Not a Trade Republic import');
        }

        return broker;
    }

    it('sends the cash to the account picked when it is in the file’s currency', async () => {
        const broker = withBrokerCashAccount(
            await readTradeRepublic(),
            euros.id,
            [euros, dollars],
        );

        expect(broker.kind === 'trade_republic' && broker.plan.cash).toEqual({
            kind: 'existing',
            accountId: euros.id,
        });
    });

    it('does not send a euro file’s cash to an account in dollars', async () => {
        const broker = withBrokerCashAccount(
            await readTradeRepublic(),
            dollars.id,
            [euros, dollars],
        );

        expect(broker.kind === 'trade_republic' && broker.plan.cash).toEqual({
            kind: 'create',
        });
    });

    it('keeps the account the cash already goes to when one in dollars is picked', async () => {
        const accounts = [euros, dollars];
        const toEuros = withBrokerCashAccount(
            await readTradeRepublic(),
            euros.id,
            accounts,
        );

        expect(withBrokerCashAccount(toEuros, dollars.id, accounts)).toBe(
            toEuros,
        );
    });
});

const RUN_OPTIONS = {
    rows: [],
    accounts: [],
    categories: [],
    banks: [],
    automationRules: [],
};

async function securitiesImport(): Promise<MyInvestorSecuritiesImport> {
    const file = parseMyInvestorSecurities(
        await fixtureGrid('myinvestor-salida.xls'),
    );

    return {
        kind: 'myinvestor_securities',
        file,
        today: TODAY,
        plan: {
            ...defaultMyInvestorSecuritiesPlan(file, []),
            currentValue: null,
        },
    };
}

/** An axios-like failure of a request to `url`, carrying the body it sent. */
function requestError(url: string, status: number): Error {
    return Object.assign(new Error('Request failed'), {
        isAxiosError: true,
        config: { url, data: '{"name":"MyInvestor · Portfolio"}' },
        response: { status },
    });
}

describe('broker import failures in Sentry', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        vi.spyOn(console, 'error').mockImplementation(() => {});
        post.mockImplementation(async (url: string) =>
            url.includes('/balances')
                ? { data: { written: 1 } }
                : {
                      data: {
                          id: 'new-1',
                          name: 'MyInvestor',
                          type: 'investment',
                          currency_code: 'EUR',
                          banking_connection_id: null,
                      },
                  },
        );
    });

    it('reports nothing about a run that went well, and tells PostHog nothing', async () => {
        const onAccountCreated = vi.fn();

        await readBrokerImport(
            fixtureFile('myinvestor-salida.xls'),
            [],
            null,
            async () => [],
            TODAY,
        );
        await runBrokerImport(await securitiesImport(), {
            ...RUN_OPTIONS,
            onAccountCreated,
        });

        expect(onAccountCreated).toHaveBeenCalledWith(
            'portfolio',
            expect.objectContaining({ id: 'new-1' }),
        );
        expect(captureException).not.toHaveBeenCalled();
        expect(captureEvent).not.toHaveBeenCalled();
    });

    it('reports failed balances to Sentry', async () => {
        post.mockImplementation(async (url: string) => {
            if (url.includes('/balances')) {
                throw requestError(url, 500);
            }

            return {
                data: { id: 'new-1', type: 'investment', currency_code: 'EUR' },
            };
        });

        const { balancesFailed } = await runBrokerImport(
            await securitiesImport(),
            RUN_OPTIONS,
        );

        expect(balancesFailed).toBe(true);
        expect(captureException).toHaveBeenCalledWith(
            expect.any(Error),
            expect.objectContaining({
                tags: {
                    feature: 'broker_import',
                    kind: 'myinvestor_securities',
                    stage: 'balances',
                    role: 'portfolio',
                },
            }),
        );
        expect(captureEvent).not.toHaveBeenCalled();
    });

    it('reports a run that threw while making an account, without its request, then rethrows', async () => {
        const error = requestError(storeAccount.url(), 500);
        post.mockRejectedValue(error);

        await expect(
            runBrokerImport(await securitiesImport(), RUN_OPTIONS),
        ).rejects.toBe(error);

        expect(captureException).toHaveBeenCalledTimes(1);
        const [reported, context] = captureException.mock.calls[0];

        expect(reported).toBeInstanceOf(Error);
        expect(reported.message).toBe('Request failed');
        expect(reported).not.toHaveProperty('config');
        expect(context).toEqual({
            tags: {
                feature: 'broker_import',
                kind: 'myinvestor_securities',
                stage: 'accounts',
            },
            extra: { status: 500 },
        });
        expect(captureEvent).not.toHaveBeenCalled();
    });

    it('keeps a refused run out of Sentry', async () => {
        post.mockRejectedValue(requestError(storeAccount.url(), 422));

        await expect(
            runBrokerImport(await securitiesImport(), RUN_OPTIONS),
        ).rejects.toThrow();

        expect(captureException).not.toHaveBeenCalled();
        expect(captureEvent).not.toHaveBeenCalled();
    });

    it('puts a run whose chosen account is gone at the accounts stage', async () => {
        const broker = await securitiesImport();

        await expect(
            runBrokerImport(
                {
                    ...broker,
                    plan: {
                        ...broker.plan,
                        portfolio: { kind: 'existing', accountId: 'gone' },
                    },
                },
                RUN_OPTIONS,
            ),
        ).rejects.toThrow('Selected account not found');

        expect(captureException).toHaveBeenCalledWith(
            expect.any(Error),
            expect.objectContaining({
                tags: expect.objectContaining({ stage: 'accounts' }),
                extra: { status: 0 },
            }),
        );
    });

    it('reports a recognised file that could not be read, with nothing of it', () => {
        const error = new TypeError('Cannot read properties of undefined');

        reportBrokerImportFailed(error, 'trade_republic', 'read');

        expect(captureException).toHaveBeenCalledWith(error, {
            tags: {
                feature: 'broker_import',
                kind: 'trade_republic',
                stage: 'read',
            },
            extra: { status: 0 },
        });
        expect(captureEvent).not.toHaveBeenCalled();
    });
});
