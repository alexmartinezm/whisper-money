import { readableDescription } from '@/components/transactions/transaction-description';
import {
    TransactionShareForm,
    useTransactionShareForm,
} from '@/components/transactions/transaction-share-form';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useFormatSharePercentage } from '@/hooks/use-format-share-percentage';
import { useLocale } from '@/hooks/use-locale';
import { mergeAuthoritativeTransactions } from '@/lib/transaction-bulk-update';
import {
    accountSharePercentage,
    effectiveSharePercentage,
    hasShareOverride,
} from '@/lib/transaction-share';
import { transactionSyncService } from '@/services/transaction-sync';
import { type Account } from '@/types/account';
import { type DecryptedTransaction } from '@/types/transaction';
import { formatDate } from '@/utils/date';
import { __ } from '@/utils/i18n';
import { parseISO } from 'date-fns';
import { useState } from 'react';
import { toast } from 'sonner';

interface TransactionShareDialogProps {
    transaction: DecryptedTransaction | null;
    accounts: Account[];
    onOpenChange: (open: boolean) => void;
    /** The row as the server answered the save, its new share included. */
    onSaved: (transaction: DecryptedTransaction) => void;
}

/**
 * "My share of this transaction": sets the user's share of one row,
 * overriding its account's, or hands it back to the account's.
 */
export function TransactionShareDialog({
    transaction,
    accounts,
    onOpenChange,
    onSaved,
}: TransactionShareDialogProps) {
    return (
        <Dialog open={!!transaction} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-[480px]">
                {transaction && (
                    // Keyed so another row opens on its own share, not the last one's.
                    <TransactionShareDialogBody
                        key={transaction.id}
                        transaction={transaction}
                        accounts={accounts}
                        onOpenChange={onOpenChange}
                        onSaved={onSaved}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

function TransactionShareDialogBody({
    transaction,
    accounts,
    onOpenChange,
    onSaved,
}: TransactionShareDialogProps & { transaction: DecryptedTransaction }) {
    const locale = useLocale();
    const formatShare = useFormatSharePercentage();
    const form = useTransactionShareForm(
        effectiveSharePercentage(transaction, accounts),
    );
    const [isSaving, setIsSaving] = useState(false);
    const accountShare = accountSharePercentage(transaction, accounts);
    const accountName =
        transaction.account?.name ??
        accounts.find((account) => account.id === transaction.account_id)?.name;

    const save = async (percentage: number | null) => {
        setIsSaving(true);

        try {
            const saved = await transactionSyncService.update(transaction.id, {
                ownership_percentage: percentage,
            });
            onSaved(mergeAuthoritativeTransactions([transaction], [saved])[0]);
            onOpenChange(false);
        } catch (error) {
            console.error('Failed to save the transaction share:', error);
            toast.error(__('Your share could not be saved.'));
        } finally {
            setIsSaving(false);
        }
    };

    return (
        <form
            className="flex min-w-0 flex-col gap-5"
            onSubmit={(event) => {
                event.preventDefault();

                if (form.percentage !== null && !isSaving) {
                    void save(form.percentage);
                }
            }}
        >
            <DialogHeader>
                <DialogTitle>{__('My share of this transaction')}</DialogTitle>
                <DialogDescription className="truncate">
                    {`${readableDescription(transaction)} · ${formatDate(
                        parseISO(transaction.transaction_date),
                        'd MMM',
                        locale,
                    )}`}
                </DialogDescription>
            </DialogHeader>

            <TransactionShareForm
                form={form}
                amount={transaction.amount}
                currencyCode={transaction.currency_code}
                accountName={accountName}
                accountShare={accountShare}
                disabled={isSaving}
            />

            <DialogFooter className="items-center sm:justify-between">
                <Button
                    type="button"
                    variant="link"
                    className="px-1 text-muted-foreground"
                    // Already the account's: there is no share of its own to drop.
                    disabled={isSaving || !hasShareOverride(transaction)}
                    onClick={() => void save(null)}
                >
                    {__("Use the account's (:share)", {
                        share: formatShare(accountShare),
                    })}
                </Button>
                <div className="flex gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        disabled={isSaving}
                        onClick={() => onOpenChange(false)}
                    >
                        {__('Cancel')}
                    </Button>
                    <Button
                        type="submit"
                        disabled={isSaving || form.percentage === null}
                    >
                        {__('Save')}
                    </Button>
                </div>
            </DialogFooter>
        </form>
    );
}
