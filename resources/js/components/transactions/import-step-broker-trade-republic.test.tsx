import { fixtureGrid, testAccount } from '@/lib/broker-imports/testing';
import { parseTradeRepublic } from '@/lib/broker-imports/trade-republic';
import {
    defaultTradeRepublicPlan,
    type TradeRepublicImport,
    type TradeRepublicPlan,
} from '@/lib/broker-imports/trade-republic-import';
import type { Account } from '@/types/account';
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import {
    ImportStepBrokerTradeRepublic,
    TradeRepublicSummaryStrip,
} from './import-step-broker-trade-republic';

vi.mock('@/contexts/privacy-mode-context', () => ({
    usePrivacyMode: () => ({ isPrivacyModeEnabled: false }),
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { locale: 'en' } }),
}));

const TODAY = '2026-03-02';

const checking = testAccount({
    id: 'checking-1',
    name: 'Everyday',
    bank: { id: 'bank-bbva', user_id: null, name: 'BBVA', logo: null },
});

async function sampleImport(
    plan: Partial<TradeRepublicPlan> = {},
): Promise<TradeRepublicImport> {
    const file = parseTradeRepublic(
        await fixtureGrid('trade-republic-sample.csv'),
    );

    return {
        kind: 'trade_republic',
        file,
        today: TODAY,
        plan: { ...defaultTradeRepublicPlan(file, [], null), ...plan },
    };
}

function renderStep(
    broker: TradeRepublicImport,
    onPlanChange = vi.fn(),
    accounts: Account[] = [checking],
) {
    render(
        <ImportStepBrokerTradeRepublic
            broker={broker}
            accounts={accounts}
            onPlanChange={onPlanChange}
            onNext={vi.fn()}
            onBack={vi.fn()}
        />,
    );

    return onPlanChange;
}

describe('ImportStepBrokerTradeRepublic', () => {
    it('prefills the cash balance worked out from the file', async () => {
        const broker = await sampleImport({ balanceToday: 123_456 });
        renderStep(broker);

        expect(
            (screen.getByLabelText('Cash balance today') as HTMLInputElement)
                .value,
        ).toBe('1,234.56');
    });

    it('takes an emptied current value as none, so the invested amount stands in', async () => {
        const onPlanChange = renderStep(
            await sampleImport({ currentValue: 5000 }),
        );
        const input = screen.getByLabelText('Current value');

        fireEvent.focus(input);
        fireEvent.change(input, { target: { value: '' } });
        fireEvent.blur(input);

        expect(onPlanChange).toHaveBeenLastCalledWith(
            expect.objectContaining({ currentValue: null }),
        );
    });

    it('hides the value fields when the portfolio is left out', async () => {
        renderStep(await sampleImport({ portfolio: { kind: 'skip' } }));

        expect(screen.queryByLabelText('Current value')).toBeNull();
    });

    it('warns, without blocking, when the cash goes to another bank', async () => {
        renderStep(
            await sampleImport({
                cash: { kind: 'existing', accountId: checking.id },
            }),
        );

        expect(screen.getByText(/which is at BBVA/)).not.toBeNull();
        expect(
            screen
                .getByRole('button', { name: 'Preview' })
                .hasAttribute('disabled'),
        ).toBe(false);
    });

    it('says an existing account gets its daily balances replaced', async () => {
        renderStep(
            await sampleImport({
                cash: { kind: 'existing', accountId: checking.id },
            }),
        );

        expect(
            screen.getByText(/Its daily balances from Jan 2, 2026 on/),
        ).not.toBeNull();
    });

    it('does not warn for a new Trade Republic account', async () => {
        renderStep(await sampleImport());

        expect(screen.queryByText(/Sure the Trade Republic cash/)).toBeNull();
    });

    it('does not offer an investment account connected to a provider for the portfolio', async () => {
        const manual = testAccount({
            id: 'etfs',
            name: 'My ETFs',
            type: 'investment',
        });
        const connected = testAccount({
            id: 'synced-broker',
            name: 'Synced broker',
            type: 'investment',
            banking_connection_id: 'connection-1',
        });
        renderStep(await sampleImport(), vi.fn(), [
            checking,
            manual,
            connected,
        ]);

        fireEvent.keyDown(screen.getAllByRole('combobox')[1], { key: 'Enter' });
        const options = screen
            .getAllByRole('option')
            .map((option) => option.textContent);

        expect(options).toContain('My ETFs · Investment');
        expect(options.join()).not.toContain('Synced broker');
    });
});

describe('ImportStepBrokerTradeRepublic with an account still encrypted on the device', () => {
    const ciphertext = 'gB7xQ2v9Lk3e+Zp0Yw==';
    const encrypted = testAccount({
        id: 'encrypted-1',
        name: ciphertext,
        name_iv: 'iv-1',
        encrypted: true,
        bank: { id: 'bank-bbva', user_id: null, name: 'BBVA', logo: null },
    });

    it('names it as encrypted in the picker and the warning, never by its ciphertext', async () => {
        renderStep(
            await sampleImport({
                cash: { kind: 'existing', accountId: encrypted.id },
            }),
            vi.fn(),
            [encrypted],
        );

        expect(
            screen.getByText(/You picked “Encrypted account”/),
        ).not.toBeNull();

        fireEvent.keyDown(screen.getAllByRole('combobox')[0], { key: 'Enter' });
        const options = screen
            .getAllByRole('option')
            .map((option) => option.textContent);

        expect(options).toContain('Encrypted account · BBVA');
        expect(document.body.textContent).not.toContain(ciphertext);
    });

    it('names it as encrypted among the accounts of last time', async () => {
        const broker = await sampleImport({
            cash: { kind: 'existing', accountId: encrypted.id },
            portfolio: { kind: 'skip' },
        });

        renderStep(
            {
                ...broker,
                memory: {
                    accountId: encrypted.id,
                    config: {
                        broker: 'trade_republic',
                        portfolioAccountId: null,
                        lastImportedAt: '2026-02-01T10:00:00.000Z',
                    },
                },
            },
            vi.fn(),
            [encrypted],
        );

        expect(screen.getByText('Last import: Feb 1, 2026')).not.toBeNull();
        expect(screen.getByText('Encrypted account')).not.toBeNull();
        expect(document.body.textContent).not.toContain(ciphertext);
    });
});

describe('ImportStepBrokerTradeRepublic with a connected cash account', () => {
    const connected: Account = {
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

    it('says only the portfolio comes in and asks for no cash balance', async () => {
        renderStep(
            await sampleImport({
                cash: { kind: 'existing', accountId: connected.id },
            }),
            vi.fn(),
            [connected],
        );

        expect(
            screen.getByText(/so only the portfolio will be imported/)
                .textContent,
        ).toContain('its transactions and balance come from the sync');
        expect(screen.queryByLabelText('Cash balance today')).toBeNull();
        // Nor are its daily balances replaced.
        expect(screen.queryByText(/Its daily balances from/)).toBeNull();
    });

    it('has nothing to preview once the portfolio is left out too', async () => {
        renderStep(
            await sampleImport({
                cash: { kind: 'existing', accountId: connected.id },
                portfolio: { kind: 'skip' },
            }),
            vi.fn(),
            [connected],
        );

        expect(
            screen.getByText(/Choose an account for the portfolio above/),
        ).not.toBeNull();
        expect(
            screen
                .getByRole('button', { name: 'Preview' })
                .hasAttribute('disabled'),
        ).toBe(true);
    });
});

describe('TradeRepublicSummaryStrip', () => {
    it('shows the gain only once a value was typed', async () => {
        const { rerender } = render(
            <TradeRepublicSummaryStrip broker={await sampleImport()} />,
        );

        expect(screen.queryByText('Gain')).toBeNull();

        rerender(
            <TradeRepublicSummaryStrip
                broker={await sampleImport({ currentValue: 30_000 })}
            />,
        );

        expect(screen.getByText('Gain')).not.toBeNull();
        expect(screen.getByText('Portfolio · current value')).not.toBeNull();
    });
});
