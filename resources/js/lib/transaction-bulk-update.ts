import { decryptedTextOf } from '@/lib/normalize-transaction';
import type {
    DecryptedTransaction,
    ServerTransaction,
} from '@/types/transaction';

/** A note a bulk edit rewrote; a row whose note it left keeps the one on screen. */
function notesChanged(
    previous: DecryptedTransaction,
    replacement: ServerTransaction,
): boolean {
    return (
        replacement.notes !== previous.notes ||
        replacement.notes_iv !== previous.notes_iv
    );
}

export function mergeAuthoritativeTransactions(
    previous: DecryptedTransaction[],
    authoritative: ServerTransaction[],
): DecryptedTransaction[] {
    const byId = new Map(
        authoritative.map((transaction) => [transaction.id, transaction]),
    );

    return previous.map((transaction) => {
        const replacement = byId.get(transaction.id);
        if (!replacement) {
            return transaction;
        }

        return {
            ...transaction,
            ...replacement,
            decryptedDescription: transaction.decryptedDescription,
            decryptedNotes: notesChanged(transaction, replacement)
                ? decryptedTextOf(replacement).decryptedNotes
                : transaction.decryptedNotes,
            bank: replacement.account?.bank ?? transaction.bank,
            labels: replacement.labels ?? [],
        };
    });
}
