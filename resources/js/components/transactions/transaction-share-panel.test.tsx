import { Dialog, DialogContent } from '@/components/ui/dialog';
import { FixedPrivacyMode } from '@/contexts/privacy-mode-context';
import { type DecryptedTransaction } from '@/types/transaction';
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import {
    TransactionSharePanel,
    TransactionShareRow,
} from './transaction-share-panel';

vi.mock('@/hooks/use-locale', () => ({
    useLocale: () => 'en-US',
}));

const encrypted = {
    id: 'tx-1',
    account_id: 'account-1',
    description: 'c2VjcmV0',
    description_iv: 'aXY=',
    amount: -8400,
    currency_code: 'EUR',
    transaction_date: '2026-12-01',
} as DecryptedTransaction;

describe('TransactionShareRow', () => {
    it('masks the share in privacy mode', () => {
        render(
            <FixedPrivacyMode enabled>
                <TransactionShareRow
                    percentage={25}
                    accountShare={50}
                    onOpen={vi.fn()}
                />
            </FixedPrivacyMode>,
        );

        const row = screen.getByTestId('transaction-share-row');
        expect(row).toHaveTextContent('Changed on this transaction');
        expect(row.textContent).not.toMatch(/\d/);
    });
});

describe('TransactionSharePanel', () => {
    function renderPanel(privacy: boolean) {
        render(
            <FixedPrivacyMode enabled={privacy}>
                <Dialog open>
                    <DialogContent>
                        <TransactionSharePanel
                            transaction={encrypted}
                            percentage={25}
                            accountShare={50}
                            onApply={vi.fn()}
                            onBack={vi.fn()}
                        />
                    </DialogContent>
                </Dialog>
            </FixedPrivacyMode>,
        );
    }

    it('names a row still encrypted on the device by its placeholder, not its ciphertext', () => {
        renderPanel(false);

        expect(
            screen.getByTestId('transaction-share-panel'),
        ).not.toHaveTextContent('c2VjcmV0');
    });

    it("masks the account's share on its way back in privacy mode", () => {
        renderPanel(true);

        const back = screen.getByRole('button', { name: /Use the account's/ });
        expect(back.textContent).not.toMatch(/\d/);
    });
});
