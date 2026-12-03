import {
    EditTransactionDialog,
    type TransactionCreateOrigin,
} from '@/components/transactions/edit-transaction-dialog';
import { useTransactionDialogData } from '@/hooks/use-transaction-dialog-data';
import { refreshPageAfterWrite } from '@/lib/refresh-page';
import {
    filterTransactionalAccounts,
    transactionalAccountId,
} from '@/types/account';
import { type Label } from '@/types/label';
import { type DecryptedTransaction } from '@/types/transaction';
import { __ } from '@/utils/i18n';
import { type ReactNode, useRef, useState } from 'react';
import { toast } from 'sonner';

interface NewTransactionDialogOptions {
    /**
     * How the page underneath learns about what was written, once the dialog
     * closes. By default the page is visited again, which remounts it (and
     * whatever opened the dialog), so the rule toast offers only "Undo"; a
     * page that can refresh its rows in place passes that instead, and the
     * dialog stays mounted to reopen for the toast's "Change category".
     */
    onSaved?: () => void;
    /**
     * A label created from inside the dialog, for a page that refreshes in
     * place and must show it in its filters and pickers without a full visit.
     */
    onLabelCreated?: (label: Label) => void;
}

/**
 * The app's "new transaction" dialog, opened on demand: its lists are fetched
 * the first time it opens, and the page underneath is refreshed once a save
 * has closed it. `dialog` must be rendered for `show` to have anything to open.
 */
export function useNewTransactionDialog(
    origin: TransactionCreateOrigin,
    { onSaved, onLabelCreated }: NewTransactionDialogOptions = {},
): {
    /**
     * Opens the dialog, on `accountId` when it is an account the user can
     * file transactions in (otherwise on the dialog's usual default).
     * Resolves to whether it opened.
     */
    show: (accountId?: string | null) => Promise<boolean>;
    loading: boolean;
    dialog: ReactNode;
} {
    const { data, loading, load } = useTransactionDialogData();
    const [open, setOpen] = useState(false);
    const [initialAccountId, setInitialAccountId] = useState<string | null>(
        null,
    );
    // Set only by the toast's "Change category", which reopens the same dialog
    // on the transaction a rule just filed away out of sight.
    const [editing, setEditing] = useState<DecryptedTransaction | null>(null);
    // A ref, not state: the dialog reports the save and closes in the same
    // batch, so a state flag would still read false in the close handler.
    const savedSomething = useRef(false);

    async function show(accountId: string | null = null): Promise<boolean> {
        if (loading) {
            return false;
        }

        const loaded = await load();

        if (!loaded) {
            return false;
        }

        if (filterTransactionalAccounts(loaded.accounts).length === 0) {
            toast.error(__('You need an account to record transactions'));

            return false;
        }

        setInitialAccountId(transactionalAccountId(loaded.accounts, accountId));
        setOpen(true);

        return true;
    }

    function handleOpenChange(next: boolean) {
        setOpen(next);

        if (next) {
            return;
        }

        setEditing(null);

        // The page underneath was rendered before any of this existed, so it
        // only learns about the new rows once the dialog is out of the way.
        if (savedSomething.current) {
            savedSomething.current = false;
            (onSaved ?? refreshPageAfterWrite)();
        }
    }

    const dialog = data && (
        <EditTransactionDialog
            transaction={editing}
            categories={data.categories}
            accounts={data.accounts}
            banks={data.banks}
            labels={data.labels}
            automationRules={data.automationRules}
            open={open}
            onOpenChange={handleOpenChange}
            onSuccess={() => {
                savedSomething.current = true;
            }}
            mode={editing ? 'edit' : 'create'}
            origin={origin}
            initialAccountId={initialAccountId}
            onLabelCreated={onLabelCreated}
            // Only while the dialog outlives the refresh: a full visit
            // remounts it, and a "Change category" left on the toast would
            // reopen nothing.
            onRequestEdit={
                onSaved
                    ? (created) => {
                          setEditing(created);
                          setOpen(true);
                      }
                    : undefined
            }
        />
    );

    return { show, loading, dialog };
}
