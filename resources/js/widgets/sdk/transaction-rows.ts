import { type Account, type Bank } from '@/types/account';
import {
    type CategorySource,
    type DecryptedTransaction,
    type TransactionSource,
} from '@/types/transaction';
import { safeLogoUrl } from './bank-logo';
import { type WidgetAccount } from './context';
import { ownDataValue, REFUSED } from './widget-input';

/**
 * The rows of `GET /transactions` as the SDK reads them, for the widget's own
 * read-only list and for the host's table, which rebuilds every row from its
 * own data with these same functions. Widget code may have run by the time
 * they are called, so the statics they use are taken here, when the module
 * loads, before any widget can.
 */
const { isArray } = Array;
const { hasOwn } = Object;
const { isFinite: isFiniteNumber } = Number;

/** More rows than any list holds; a longer (or sparse) one is not walked. */
const MAX_ROWS = 50_000;

export function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null;
}

interface NamedRef {
    id: string;
    name: string;
}

/**
 * A row of `GET /transactions` (TransactionResource), the fields read here. A
 * part of a split carries the `split_parent_id` its siblings share; a field
 * still encrypted on the device comes as ''.
 */
export interface ApiTransaction {
    /** The row as the API answered it, which the formatters receive. */
    raw: Readonly<Record<string, unknown>>;
    id: string;
    transaction_date: string;
    description: string;
    amount: number;
    currency: string;
    account: NamedRef | null;
    category: NamedRef | null;
    category_source: CategorySource | null;
    labels: NamedRef[];
    source: TransactionSource;
    notes: string | null;
    creditor_name: string | null;
    debtor_name: string | null;
    split_parent_id: string | null;
}

function stringOrNull(value: unknown): string | null {
    return typeof value === 'string' ? value : null;
}

/**
 * A field of a value the widget handed over, read once and only from an own
 * data property: a getter is widget code, and may answer something else the
 * second time (see widget-input.ts).
 */
function field(row: object, key: string): unknown {
    const value = ownDataValue(row, key);

    return value === REFUSED ? undefined : value;
}

/**
 * A list the widget handed over as a new list of what `read` makes of each
 * element, walked by index: its own `map` or `filter` is never called.
 */
function listOf<T>(value: unknown, read: (item: unknown) => T | null): T[] {
    const items: T[] = [];

    if (!isArray(value)) {
        return items;
    }

    const length = field(value, 'length');

    if (typeof length !== 'number' || length > MAX_ROWS) {
        return items;
    }

    for (let index = 0; index < length; index++) {
        const item = read(field(value, `${index}`));

        if (item !== null) {
            items[items.length] = item;
        }
    }

    return items;
}

function namedRef(value: unknown): NamedRef | null {
    if (!isRecord(value)) {
        return null;
    }

    const id = field(value, 'id');
    const name = field(value, 'name');

    return typeof id === 'string' && typeof name === 'string'
        ? { id, name }
        : null;
}

/**
 * One API row, or null when it lacks what a line needs (an id, a date, an
 * amount and its currency): widget data is whatever the widget handed over.
 */
export function apiTransaction(value: unknown): ApiTransaction | null {
    if (!isRecord(value)) {
        return null;
    }

    const id = field(value, 'id');
    const date = field(value, 'transaction_date');
    const amount = field(value, 'amount');
    const currency = field(value, 'currency');

    if (
        typeof id !== 'string' ||
        typeof date !== 'string' ||
        typeof amount !== 'number' ||
        !isFiniteNumber(amount) ||
        typeof currency !== 'string'
    ) {
        return null;
    }

    const description = field(value, 'description');

    return {
        raw: value,
        id,
        transaction_date: date,
        description: typeof description === 'string' ? description : '',
        amount,
        currency,
        account: namedRef(field(value, 'account')),
        category: namedRef(field(value, 'category')),
        category_source: stringOrNull(
            field(value, 'category_source'),
        ) as CategorySource | null,
        labels: listOf(field(value, 'labels'), namedRef),
        source: (stringOrNull(field(value, 'source')) ??
            undefined) as TransactionSource,
        notes: stringOrNull(field(value, 'notes')),
        creditor_name: stringOrNull(field(value, 'creditor_name')),
        debtor_name: stringOrNull(field(value, 'debtor_name')),
        split_parent_id: stringOrNull(field(value, 'split_parent_id')),
    };
}

/** The rows of `transactions`: a list, or a `paginate: "all"` answer. */
export function apiTransactions(value: unknown): ApiTransaction[] {
    return listOf(
        isRecord(value) && !isArray(value) ? field(value, 'data') : value,
        apiTransaction,
    );
}

function bankOf(account: WidgetAccount | undefined): Bank | undefined {
    return account?.bankName
        ? {
              id: '',
              user_id: null,
              name: account.bankName,
              logo: safeLogoUrl(account.bankLogo),
          }
        : undefined;
}

/**
 * An API row as the shape the app's own table holds its rows in: a part of a
 * split keeps its `split_parent_id` (its siblings come with the row a dialog
 * opens on). Notes the server could not read ('') are left out.
 */
export function toHeldTransaction(
    row: ApiTransaction,
    accounts: Readonly<Record<string, WidgetAccount>>,
): DecryptedTransaction {
    const notes = row.notes === '' ? null : row.notes;

    return {
        id: row.id,
        user_id: '',
        account_id: row.account?.id ?? '',
        category_id: row.category?.id ?? null,
        description: row.description,
        description_iv: null,
        decryptedDescription: row.description,
        transaction_date: row.transaction_date,
        amount: row.amount,
        currency_code: row.currency,
        notes,
        notes_iv: null,
        decryptedNotes: notes,
        source: row.source,
        category_source: row.category_source,
        label_ids: row.labels.map((label) => label.id),
        creditor_name: row.creditor_name,
        debtor_name: row.debtor_name,
        split_parent_id: row.split_parent_id,
        created_at: '',
        updated_at: '',
        // The rows read only the name, the bank its logo and name.
        account: (row.account ?? undefined) as Account | undefined,
        bank:
            row.account && hasOwn(accounts, row.account.id)
                ? bankOf(accounts[row.account.id])
                : undefined,
    };
}
