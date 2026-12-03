import {
    readBrokerImport,
    withBrokerCashAccount,
} from '@/lib/broker-imports/broker-import';
import { fixtureFile, testAccount } from '@/lib/broker-imports/testing';
import { describe, expect, it, vi } from 'vitest';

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
});
