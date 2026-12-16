import { PrivacyModeProvider } from '@/contexts/privacy-mode-context';
import {
    type AppCellContext,
    type AppColumnDef,
    appTableOptions,
} from '@/lib/table-features';
import type { CreditCardPayment } from '@/types/account';
import type { DecryptedTransaction } from '@/types/transaction';
import { flexRender, useTable } from '@tanstack/react-table';
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { createTransactionColumns } from './transaction-columns';

vi.mock('@/hooks/use-locale', () => ({
    useLocale: () => 'en-US',
}));

function categoryClassName(
    columns: AppColumnDef<DecryptedTransaction>[],
): string {
    const category = columns.find(
        (column) =>
            'accessorKey' in column && column.accessorKey === 'category_id',
    );

    return (category?.meta as { cellClassName?: string }).cellClassName ?? '';
}

function buildColumnsOptions() {
    return {
        categories: [],
        accounts: [],
        banks: [],
        labels: [],
        onEdit: () => {},
        onDuplicate: () => {},
        onDelete: () => {},
        onUpdate: () => {},
        onReEvaluateRules: () => {},
        onAutomate: () => {},
        onSplit: () => {},
        onUnsplit: vi.fn(),
    };
}

function buildColumns(statementPayments?: Map<string, CreditCardPayment>) {
    return createTransactionColumns({
        ...buildColumnsOptions(),
        statementPayments,
    });
}

describe('createTransactionColumns headings', () => {
    function Headings() {
        const table = useTable({
            ...appTableOptions,
            data: [],
            columns: buildColumns(),
            state: {
                columnVisibility: { creditor_name: true, debtor_name: true },
            },
        });

        return (
            <div>
                {table.getFlatHeaders().map((header) => (
                    <div key={header.id}>
                        {flexRender(
                            header.column.columnDef.header,
                            header.getContext(),
                        )}
                    </div>
                ))}
            </div>
        );
    }

    it('has no Date column: the day headers carry the date', () => {
        expect(
            buildColumns().some(
                (column) =>
                    column.id === 'transaction_date' ||
                    ('accessorKey' in column &&
                        column.accessorKey === 'transaction_date'),
            ),
        ).toBe(false);
    });

    it('labels every column without a control to sort by it', () => {
        render(<Headings />);

        expect(screen.getByText('Category')).toBeInTheDocument();
        expect(screen.getByText('Creditor')).toBeInTheDocument();
        expect(screen.getByText('Debtor')).toBeInTheDocument();
        expect(screen.queryByRole('button')).toBeNull();
    });

    it('pads the Category column as the first one after the checkbox', () => {
        expect(categoryClassName(buildColumns())).toContain('pl-2');
    });
});

describe('createTransactionColumns amount', () => {
    function renderAmount(
        transaction: DecryptedTransaction,
        options: Partial<Parameters<typeof createTransactionColumns>[0]> = {},
    ) {
        const amount = createTransactionColumns({
            ...buildColumnsOptions(),
            ...options,
        }).find(
            (column) =>
                'accessorKey' in column && column.accessorKey === 'amount',
        );

        render(
            <PrivacyModeProvider>
                {(
                    amount?.cell as (
                        context: AppCellContext<DecryptedTransaction, unknown>,
                    ) => React.ReactNode
                )?.({
                    row: {
                        getValue: () => transaction.amount,
                        original: transaction,
                    },
                } as unknown as AppCellContext<DecryptedTransaction, unknown>)}
            </PrivacyModeProvider>,
        );
    }

    it('shows the amount in the currency the transaction was made in', () => {
        renderAmount({
            amount: -1200,
            // The account is in euros; the row is not, and the table shows the
            // row as it stands rather than converting it.
            currency_code: 'USD',
        } as DecryptedTransaction);

        expect(screen.getByText(/\$/)).toBeInTheDocument();
        expect(screen.queryByText(/€/)).not.toBeInTheDocument();
    });

    it('draws a row whose stored currency is not a code Intl takes', () => {
        renderAmount({
            amount: -1200,
            currency_code: 'N/A',
        } as DecryptedTransaction);

        expect(screen.getByText(/12\.00.*N\/A/)).toBeInTheDocument();
    });

    const sharedRow = {
        amount: -6240,
        currency_code: 'EUR',
        ownership_percentage: 25,
        effective_ownership_percentage: 25,
    } as DecryptedTransaction;

    it('shows the whole amount and no share while the TransactionShare flag is off', () => {
        renderAmount(sharedRow);

        expect(screen.getByText('-€62.40')).toBeTruthy();
        expect(screen.queryByTestId('transaction-share-chip')).toBeNull();
        expect(screen.queryByText(/^of /)).toBeNull();
    });

    it('shows the part that is yours, its share and the total with the flag on', () => {
        renderAmount(sharedRow, { showShare: true });

        expect(screen.getByText('-€15.60')).toBeTruthy();
        expect(screen.getByTestId('transaction-share-chip')).toBeTruthy();
        expect(screen.getByText('of €62.40')).toBeTruthy();
    });
});

describe('createTransactionColumns statement payments', () => {
    const payment: CreditCardPayment = {
        transaction_id: 'payment-1',
        date: '2026-09-13',
        amount: 96335,
        period_from: '2026-08-07',
        closing_date: '2026-09-06',
        due_date: '2026-09-26',
    };

    function renderDescription(
        transaction: DecryptedTransaction,
        statementPayments?: Map<string, CreditCardPayment>,
    ) {
        const description = buildColumns(statementPayments).find(
            (column) =>
                'accessorKey' in column &&
                column.accessorKey === 'decryptedDescription',
        );

        render(
            <PrivacyModeProvider>
                {(
                    description?.cell as (
                        context: AppCellContext<DecryptedTransaction, unknown>,
                    ) => React.ReactNode
                )?.({
                    row: { original: transaction },
                    table: { store: { state: { columnVisibility: {} } } },
                } as unknown as AppCellContext<DecryptedTransaction, unknown>)}
            </PrivacyModeProvider>,
        );
    }

    const row = (id: string) =>
        ({
            id,
            description: 'Merpag Débito -> BBVA Crédito',
            label_ids: [],
            notes: null,
        }) as unknown as DecryptedTransaction;

    it('notes the statement a repayment pays under its description', () => {
        renderDescription(
            row('payment-1'),
            new Map([[payment.transaction_id, payment]]),
        );

        const note = screen.getByTestId('statement-payment-note');
        // Its own line under the description, not a pill beside it.
        expect(
            screen
                .getByText('Merpag Débito -> BBVA Crédito')
                .compareDocumentPosition(note) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        expect(note.querySelector('svg')).not.toBeNull();
        expect(note).toHaveTextContent(
            /^Statement payment Aug 7(, 2026)? – Sep 6(, 2026)?$/,
        );
    });

    it('leaves other rows without the note', () => {
        renderDescription(
            row('purchase-1'),
            new Map([[payment.transaction_id, payment]]),
        );

        expect(
            screen.queryByTestId('statement-payment-note'),
        ).not.toBeInTheDocument();
    });

    it('notes it on each part of a split repayment, whose payment points at the original', () => {
        renderDescription(
            {
                ...row('part-1'),
                split_parent_id: 'payment-1',
            } as DecryptedTransaction,
            new Map([[payment.transaction_id, payment]]),
        );

        expect(
            screen.getByTestId('statement-payment-note'),
        ).toBeInTheDocument();
    });

    it('shows no note outside a credit card page', () => {
        renderDescription(row('payment-1'));

        expect(
            screen.queryByTestId('statement-payment-note'),
        ).not.toBeInTheDocument();
    });
});

describe('createTransactionColumns select checkboxes', () => {
    const ROWS = [
        { id: 'tx-1', label_ids: [], notes: null, currency_code: 'EUR' },
        { id: 'tx-2', label_ids: [], notes: null, currency_code: 'EUR' },
    ] as unknown as DecryptedTransaction[];

    /** The select heading and the first row's checkbox, one row of two ticked. */
    function SelectCheckboxes() {
        const table = useTable({
            ...appTableOptions,
            data: ROWS,
            columns: buildColumns(),
            getRowId: (row) => row.id,
            state: { rowSelection: { 'tx-1': true } },
        });
        const header = table
            .getFlatHeaders()
            .find((heading) => heading.id === 'select');
        const cell = table
            .getRowModel()
            .rows[0].getVisibleCells()
            .find((rowCell) => rowCell.column.id === 'select');

        return (
            <>
                {header &&
                    flexRender(
                        header.column.columnDef.header,
                        header.getContext(),
                    )}
                {cell &&
                    flexRender(cell.column.columnDef.cell, cell.getContext())}
            </>
        );
    }

    function renderSelectCheckboxes() {
        render(<SelectCheckboxes />);

        return {
            header: screen.getByRole('checkbox', { name: 'Select all' }),
            row: screen.getByRole('checkbox', { name: 'Select row' }),
        };
    }

    // Narrow lists switch to cards, which select from their category circle,
    // so the table's checkbox has no phone-sized variant any more.
    it('draws the same plain checkbox in the heading and the rows', () => {
        const { header, row } = renderSelectCheckboxes();

        expect(row.className).not.toContain('max-md:');
        expect(header.className).toBe(row.className);
    });

    // TanStack's "some rows selected" also holds when all are: the heading
    // reads indeterminate only while some, not all, are ticked.
    it('reads the heading as indeterminate while one row of two is ticked', () => {
        const { header, row } = renderSelectCheckboxes();

        expect(row.getAttribute('data-state')).toBe('checked');
        expect(header.getAttribute('data-state')).toBe('indeterminate');
    });
});

describe('createTransactionColumns split parts', () => {
    function renderDescription(transaction: DecryptedTransaction) {
        const description = buildColumns().find(
            (column) =>
                'accessorKey' in column &&
                column.accessorKey === 'decryptedDescription',
        );

        render(
            <PrivacyModeProvider>
                {(
                    description?.cell as (
                        context: AppCellContext<DecryptedTransaction, unknown>,
                    ) => React.ReactNode
                )?.({
                    row: { original: transaction },
                    table: { store: { state: { columnVisibility: {} } } },
                } as unknown as AppCellContext<DecryptedTransaction, unknown>)}
            </PrivacyModeProvider>,
        );
    }

    const whole = {
        id: 'tx-1',
        description: 'MERCADONA S.A.',
        label_ids: [],
        notes: null,
        currency_code: 'EUR',
    } as unknown as DecryptedTransaction;

    it('marks a part of a split beside its description', () => {
        renderDescription({ ...whole, split_parent_id: 'tx-0' });

        expect(
            screen.getByRole('button', {
                name: 'This transaction is part of a split',
            }),
        ).toBeInTheDocument();
        expect(screen.getByText('MERCADONA S.A.')).toBeInTheDocument();
    });

    it('leaves a whole transaction unmarked', () => {
        renderDescription(whole);

        expect(screen.queryByTestId('split-origin')).not.toBeInTheDocument();
    });
});

describe('createTransactionColumns description mark', () => {
    function renderDescription(
        markOf?: (transaction: DecryptedTransaction) => React.ReactNode,
    ) {
        const description = createTransactionColumns({
            ...buildColumnsOptions(),
            markOf,
        }).find(
            (column) =>
                'accessorKey' in column &&
                column.accessorKey === 'decryptedDescription',
        );

        render(
            <PrivacyModeProvider>
                {(
                    description?.cell as (
                        context: AppCellContext<DecryptedTransaction, unknown>,
                    ) => React.ReactNode
                )?.({
                    row: {
                        original: {
                            id: 'tx-1',
                            description: 'Spotify',
                            label_ids: [],
                            notes: null,
                        },
                    },
                    table: { store: { state: { columnVisibility: {} } } },
                } as unknown as AppCellContext<DecryptedTransaction, unknown>)}
            </PrivacyModeProvider>,
        );
    }

    it('draws the mark right after the description', () => {
        renderDescription((transaction) => (
            <button type="button" aria-label={`Mark ${transaction.id}`} />
        ));

        const mark = screen.getByRole('button', { name: 'Mark tx-1' });

        expect(mark.previousElementSibling).toHaveTextContent('Spotify');
    });

    it('draws nothing more without one', () => {
        renderDescription();

        expect(screen.getByText('Spotify')).toBeInTheDocument();
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });
});
