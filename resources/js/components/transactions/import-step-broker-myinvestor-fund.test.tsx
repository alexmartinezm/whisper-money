import { parseMyInvestorFund } from '@/lib/broker-imports/myinvestor-fund';
import {
    defaultMyInvestorFundPlan,
    type MyInvestorFundImport,
} from '@/lib/broker-imports/myinvestor-fund-import';
import { fixtureGrid, testAccount } from '@/lib/broker-imports/testing';
import type { Account } from '@/types/account';
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { ImportStepBrokerMyInvestorFund } from './import-step-broker-myinvestor-fund';

vi.mock('@/contexts/privacy-mode-context', () => ({
    usePrivacyMode: () => ({ isPrivacyModeEnabled: false }),
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { locale: 'en' } }),
}));

const holderA = testAccount({
    id: 'holder-a',
    name: 'Index fund (mine)',
    type: 'investment',
});

async function fundImport(
    fileName: string,
    overrides: Partial<MyInvestorFundImport> = {},
): Promise<MyInvestorFundImport> {
    const file = parseMyInvestorFund(
        await fixtureGrid('myinvestor-fund.csv'),
        fileName,
    );

    return {
        kind: 'myinvestor_fund',
        file,
        today: '2026-07-01',
        plan: defaultMyInvestorFundPlan(file),
        ...overrides,
    };
}

/** What an earlier import of the fixture into the account left. */
function otherHolderLink(
    accountId: string,
): MyInvestorFundImport['otherHolderLink'] {
    return {
        accountId,
        config: {
            broker: 'myinvestor_fund',
            isin: 'ES0000000009',
            lastImportedAt: '2026-01-01T00:00:00.000Z',
        },
    };
}

function renderStep(
    broker: MyInvestorFundImport,
    onPlanChange = vi.fn(),
    accounts: Account[] = [holderA],
) {
    render(
        <ImportStepBrokerMyInvestorFund
            broker={broker}
            accounts={accounts}
            onPlanChange={onPlanChange}
            onNext={vi.fn()}
            onBack={vi.fn()}
        />,
    );

    return onPlanChange;
}

describe('ImportStepBrokerMyInvestorFund', () => {
    it('names the new account after the ISIN in the file name', async () => {
        renderStep(await fundImport('Plusvalías fondo ES0000000009.csv'));

        expect(screen.getByText('Fund ES0000000009')).toBeTruthy();
        expect(screen.queryByLabelText('Fund name or ISIN')).toBeNull();
        expect(
            screen
                .getByRole('button', { name: 'Preview' })
                .hasAttribute('disabled'),
        ).toBe(false);
    });

    it('asks for the fund when the file name has no ISIN, and waits for it', async () => {
        const onPlanChange = renderStep(await fundImport('export.csv'));

        expect(
            screen
                .getByRole('button', { name: 'Preview' })
                .hasAttribute('disabled'),
        ).toBe(true);

        fireEvent.change(screen.getByLabelText('Fund name or ISIN'), {
            target: { value: 'My index fund' },
        });

        expect(onPlanChange).toHaveBeenCalledWith(
            expect.objectContaining({ fund: 'My index fund' }),
        );
    });

    it("asks where a file goes that doesn't continue the fund's account", async () => {
        const onPlanChange = renderStep(
            await fundImport('Plusvalías fondo ES0000000009.csv', {
                otherHolderLink: otherHolderLink(holderA.id),
            }),
        );

        expect(
            screen.getByText(
                /This fund already went into “Index fund \(mine\)”/,
            ),
        ).toBeTruthy();
        expect(
            screen
                .getByRole('button', { name: 'Preview' })
                .hasAttribute('disabled'),
        ).toBe(true);

        fireEvent.click(
            screen.getByRole('button', {
                name: "Another holder's: new account",
            }),
        );

        expect(onPlanChange).toHaveBeenCalledWith(
            expect.objectContaining({
                portfolio: { kind: 'create' },
                otherHolderAnswered: true,
            }),
        );
    });

    it('only offers investment accounts kept in the file’s currency and not connected to a bank', async () => {
        const dollars = testAccount({
            id: 'dollars',
            name: 'Dollar fund',
            type: 'investment',
            currency_code: 'USD',
        });
        const connected = testAccount({
            id: 'synced-broker',
            name: 'Synced broker',
            type: 'investment',
            banking_connection_id: 'connection-1',
        });
        renderStep(
            await fundImport('Plusvalías fondo ES0000000009.csv'),
            vi.fn(),
            [holderA, dollars, connected],
        );

        fireEvent.keyDown(screen.getByRole('combobox'), { key: 'Enter' });
        const options = screen
            .getAllByRole('option')
            .map((option) => option.textContent)
            .join();

        expect(options).toContain('Index fund (mine) · Investment');
        expect(options).not.toContain('Dollar fund');
        expect(options).not.toContain('Synced broker');
    });

    it('names an account still encrypted on the device as such, never by its ciphertext', async () => {
        const ciphertext = 'gB7xQ2v9Lk3e+Zp0Yw==';
        const encrypted = testAccount({
            id: 'encrypted-1',
            name: ciphertext,
            name_iv: 'iv-1',
            encrypted: true,
            type: 'investment',
        });
        renderStep(
            await fundImport('Plusvalías fondo ES0000000009.csv', {
                otherHolderLink: otherHolderLink(encrypted.id),
            }),
            vi.fn(),
            [encrypted],
        );

        expect(
            screen.getByText(/This fund already went into “Encrypted account”/),
        ).toBeTruthy();
        expect(
            screen.getByRole('button', {
                name: 'Units were sold: update “Encrypted account”',
            }),
        ).toBeTruthy();
        expect(document.body.textContent).not.toContain(ciphertext);
    });
});
