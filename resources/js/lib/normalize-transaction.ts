import {
    type DecryptedTransaction,
    type ServerTransaction,
    type Transaction,
} from '@/types/transaction';

/** The text a row can show: none for a legacy row still encrypted on the device. */
export function decryptedTextOf(
    tx: Pick<
        Transaction,
        'description' | 'description_iv' | 'notes' | 'notes_iv'
    >,
): Pick<DecryptedTransaction, 'decryptedDescription' | 'decryptedNotes'> {
    return {
        decryptedDescription: tx.description_iv ? '' : tx.description,
        decryptedNotes: tx.notes_iv ? null : tx.notes || null,
    };
}

/**
 * Everything the table reads that the payload does not carry ready to use: a
 * date trimmed to its day, the text a legacy encrypted row can show, the
 * account's bank hoisted onto the row, and labels present as both the objects
 * and the ids the columns filter on.
 */
export function normalizeTransaction(
    tx: ServerTransaction,
): DecryptedTransaction {
    return {
        ...tx,
        transaction_date: String(tx.transaction_date).slice(0, 10),
        ...decryptedTextOf(tx),
        bank: tx.account?.bank || undefined,
        labels: tx.labels || [],
        label_ids: tx.labels?.map((l) => l.id) || [],
    };
}
