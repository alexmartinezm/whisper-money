import {
    FixedPrivacyMode,
    PrivacyModeProvider,
} from '@/contexts/privacy-mode-context';
import { transactionSyncService } from '@/services/transaction-sync';
import { type Account } from '@/types/account';
import {
    type DecryptedTransaction,
    type ServerTransaction,
} from '@/types/transaction';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { toast } from 'sonner';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { TransactionShareDialog } from './transaction-share-dialog';

vi.mock('@/hooks/use-locale', () => ({
    useLocale: () => 'en-US',
}));

vi.mock('@/services/transaction-sync', () => ({
    transactionSyncService: { update: vi.fn() },
}));

vi.mock('sonner', () => ({
    toast: { error: vi.fn(), success: vi.fn() },
}));

const account = {
    id: 'account-1',
    name: 'BBVA Personal',
    ownership_percentage: 100,
} as Account;

function transaction(
    overrides: Partial<DecryptedTransaction> = {},
): DecryptedTransaction {
    return {
        id: 'txn-1',
        account_id: 'account-1',
        account,
        description: 'La Tagliatella',
        decryptedDescription: 'La Tagliatella',
        description_iv: null,
        transaction_date: '2026-12-12',
        amount: -8400,
        currency_code: 'EUR',
        ...overrides,
    } as DecryptedTransaction;
}

/** What the server answers an update with: its own row, share resolved. */
function answerWith(overrides: Partial<ServerTransaction>) {
    vi.mocked(transactionSyncService.update).mockResolvedValue({
        id: 'txn-1',
        account_id: 'account-1',
        account,
        description: 'La Tagliatella',
        transaction_date: '2026-12-12',
        amount: -8400,
        currency_code: 'EUR',
        labels: [],
        ...overrides,
    } as never);
}

function renderDialog(row: DecryptedTransaction = transaction()) {
    const onSaved = vi.fn();
    const onOpenChange = vi.fn();

    render(
        <PrivacyModeProvider>
            <TransactionShareDialog
                transaction={row}
                accounts={[account]}
                onOpenChange={onOpenChange}
                onSaved={onSaved}
            />
        </PrivacyModeProvider>,
    );

    return { onSaved, onOpenChange };
}

const percentageField = () =>
    screen.getByLabelText('Percentage') as HTMLInputElement;
const amountField = () =>
    screen.getByLabelText('Or the amount') as HTMLInputElement;
const mine = () => screen.getByTestId('transaction-share-mine').textContent;
const rest = () => screen.getByTestId('transaction-share-rest').textContent;

describe('TransactionShareDialog', () => {
    beforeEach(() => {
        vi.mocked(transactionSyncService.update).mockReset();
        vi.mocked(transactionSyncService.update).mockResolvedValue({} as never);
    });

    it('opens on the share that applies, with the row it is about', () => {
        renderDialog();

        expect(screen.getByText('My share of this transaction')).toBeTruthy();
        expect(screen.getByText('La Tagliatella · Dec 12')).toBeTruthy();
        expect(percentageField().value).toBe('100');
        expect(mine()).toBe('-€84.00');
        expect(screen.getByRole('button', { name: '100%' }).ariaPressed).toBe(
            'true',
        );
    });

    it('moves the percentage, the amount and the preview with a preset', () => {
        renderDialog();

        fireEvent.click(screen.getByRole('button', { name: '50%' }));

        expect(percentageField().value).toBe('50');
        expect(amountField().value).toBe('42.00');
        expect(mine()).toBe('-€42.00');
        expect(rest()).toBe("Doesn't count: €42.00");
        expect(screen.getByRole('button', { name: '50%' }).ariaPressed).toBe(
            'true',
        );
    });

    it('turns a typed amount into a share: 30 of 84 is 35.71 %', () => {
        renderDialog();

        fireEvent.focus(amountField());
        fireEvent.change(amountField(), { target: { value: '30' } });

        expect(percentageField().value).toBe('35.71');
        expect(mine()).toBe('-€30.00');
    });

    it('saves the share on the transaction', async () => {
        answerWith({
            ownership_percentage: 25,
            effective_ownership_percentage: 25,
        });
        const { onSaved, onOpenChange } = renderDialog();

        fireEvent.change(percentageField(), { target: { value: '25' } });
        fireEvent.click(screen.getByRole('button', { name: 'Save' }));

        await waitFor(() => expect(onSaved).toHaveBeenCalled());
        expect(transactionSyncService.update).toHaveBeenCalledWith('txn-1', {
            ownership_percentage: 25,
        });
        expect(onSaved.mock.calls[0][0]).toMatchObject({
            ownership_percentage: 25,
            effective_ownership_percentage: 25,
            decryptedDescription: 'La Tagliatella',
        });
        expect(onOpenChange).toHaveBeenCalledWith(false);
    });

    it("hands the row back to the account's share with null", async () => {
        // The account's share changed since the page loaded: the row takes the
        // server's, not the one this page still holds.
        answerWith({
            ownership_percentage: null,
            effective_ownership_percentage: 50,
        });
        const { onSaved } = renderDialog(
            transaction({ ownership_percentage: 25 }),
        );

        expect(percentageField().value).toBe('25');
        fireEvent.click(
            screen.getByRole('button', { name: "Use the account's (100%)" }),
        );

        await waitFor(() => expect(onSaved).toHaveBeenCalled());
        expect(transactionSyncService.update).toHaveBeenCalledWith('txn-1', {
            ownership_percentage: null,
        });
        expect(onSaved.mock.calls[0][0]).toMatchObject({
            ownership_percentage: null,
            effective_ownership_percentage: 50,
        });
    });

    it('keeps the dialog open and the row as it was when the save fails', async () => {
        vi.mocked(transactionSyncService.update).mockRejectedValue(
            new Error('422'),
        );
        vi.spyOn(console, 'error').mockImplementation(() => undefined);
        const { onSaved, onOpenChange } = renderDialog();

        fireEvent.change(percentageField(), { target: { value: '25' } });
        fireEvent.click(screen.getByRole('button', { name: 'Save' }));

        await waitFor(() =>
            expect(toast.error).toHaveBeenCalledWith(
                'Your share could not be saved.',
            ),
        );
        expect(onSaved).not.toHaveBeenCalled();
        expect(onOpenChange).not.toHaveBeenCalled();
        expect(
            (screen.getByRole('button', { name: 'Save' }) as HTMLButtonElement)
                .disabled,
        ).toBe(false);
    });

    it('rounds the part a share makes yours as the server does: half away from zero', () => {
        renderDialog(transaction({ amount: -50 }));

        fireEvent.click(screen.getByRole('button', { name: '33%' }));

        // 33 % of 0.50 is 0.165: a charge rounds to -0.17 like a refund to 0.17.
        expect(mine()).toBe('-€0.17');
    });

    it('will not save a share it cannot read', () => {
        renderDialog();

        fireEvent.change(percentageField(), { target: { value: '120' } });

        expect(
            (screen.getByRole('button', { name: 'Save' }) as HTMLButtonElement)
                .disabled,
        ).toBe(true);
        expect(screen.getByText('Enter a share from 0 to 100.')).toBeTruthy();
    });

    it('has nothing to hand back while the row already follows its account', () => {
        renderDialog();

        expect(
            (
                screen.getByRole('button', {
                    name: "Use the account's (100%)",
                }) as HTMLButtonElement
            ).disabled,
        ).toBe(true);
    });

    it("masks the account's share in privacy mode, on the hint and the way back", () => {
        render(
            <FixedPrivacyMode enabled>
                <TransactionShareDialog
                    transaction={transaction({
                        ownership_percentage: 25,
                        account: { ...account, ownership_percentage: 50 },
                    })}
                    accounts={[account]}
                    onOpenChange={vi.fn()}
                    onSaved={vi.fn()}
                />
            </FixedPrivacyMode>,
        );

        const back = screen.getByRole('button', { name: /Use the account's/ });
        const hint = screen.getByText(/Only this transaction changes/);
        expect(back.textContent).not.toMatch(/\d/);
        expect(hint.textContent).toContain('BBVA Personal');
        expect(hint.textContent).not.toMatch(/\d/);
    });
});
