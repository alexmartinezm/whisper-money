import { PrivacyModeProvider } from '@/contexts/privacy-mode-context';
import { summarizeDay } from '@/lib/transaction-day-groups';
import { type DecryptedTransaction } from '@/types/transaction';
import { type TransactionTableSource } from '@/types/transaction-table-source';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { TransactionTable } from './transaction-table';

/*
 * The table as the pages mount it, on the real TanStack table, columns, day
 * headers, desktop rows, compact list and bulk bar: what each control draws
 * must follow the table's state as it changes, not only its first render.
 */

vi.mock('@/hooks/use-locale', () => ({ useLocale: () => 'en-US' }));

vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<object>()),
    usePage: () => ({
        props: {
            auth: { user: { currency_code: 'EUR' }, hasProPlan: true },
            features: { transactionSplitting: true },
            subscriptionsEnabled: false,
            aiCategorizationUpsellRate: 0,
            locale: 'en-US',
        },
    }),
}));

const viewport = vi.hoisted(() => ({ isMobile: false, listWidth: 1100 }));
vi.mock('@/hooks/use-mobile', () => ({ useIsMobile: () => viewport.isMobile }));
vi.mock('@/hooks/use-element-width', () => ({
    useElementWidth: () => [() => undefined, viewport.listWidth],
}));

vi.mock('@/components/transactions/transaction-filters', () => ({
    TransactionFilters: ({
        actions,
        trailing,
    }: {
        actions: React.ReactNode;
        trailing: React.ReactNode;
    }) => (
        <div>
            <div data-testid="page-toolbar">{actions}</div>
            <div data-testid="filters-trailing">{trailing}</div>
        </div>
    ),
}));

vi.mock('@/components/transactions/transaction-row-dialogs', () => ({
    TransactionRowDialogs: ({
        editing,
    }: {
        editing: { editTransaction: DecryptedTransaction | null };
    }) => <output data-testid="editing">{editing.editTransaction?.id}</output>,
}));

const ROWS = [
    {
        id: 'a',
        transaction_date: '2026-10-26',
        amount: -1250,
        currency_code: 'EUR',
        description: 'Coffee',
        notes: 'with Ana',
        label_ids: [],
    },
    {
        id: 'b',
        transaction_date: '2026-10-26',
        amount: -750,
        currency_code: 'EUR',
        description: 'Bakery',
        notes: null,
        label_ids: [],
    },
    {
        id: 'c',
        transaction_date: '2026-10-21',
        amount: 300000,
        currency_code: 'EUR',
        description: 'Salary',
        notes: null,
        label_ids: [],
    },
] as unknown as DecryptedTransaction[];

function source(): TransactionTableSource {
    return {
        rows: ROWS,
        heldRows: ROWS,
        setRows: vi.fn(),
        isLoading: false,
        filters: {} as TransactionTableSource['filters'],
        onFiltersChange: vi.fn(),
        facets: [],
        daySummaryOf: (date) =>
            summarizeDay(
                ROWS.filter((row) => row.transaction_date === date),
                (transaction) => transaction.amount,
            ),
        pagination: {
            displayedCount: 3,
            rowCountLabel: 'transactions loaded',
            hasMore: false,
            isLoadingMore: false,
            loadMore: vi.fn(),
            loadsOnScroll: false,
        },
        reload: vi.fn(),
        countMatching: vi.fn().mockResolvedValue(3),
        queryKey: 0,
    };
}

function renderTable() {
    return render(
        <PrivacyModeProvider>
            <TransactionTable
                source={source()}
                categories={[]}
                accounts={[]}
                banks={[]}
                labels={[]}
                automationRules={[]}
                renderToolbar={({ columnPicker }) => columnPicker}
            />
        </PrivacyModeProvider>,
    );
}

function rowOf(description: string): HTMLElement {
    return screen
        .getAllByTestId('transaction-table-row')
        .find((row) => within(row).queryByText(description)) as HTMLElement;
}

function rowCheckbox(description: string): HTMLElement {
    return within(rowOf(description)).getByRole('checkbox', {
        name: 'Select row',
    });
}

function selectAll(): HTMLElement {
    return screen.getByRole('checkbox', { name: 'Select all' });
}

/** What a checkbox or row reads: checked, unchecked, indeterminate, selected. */
function stateOf(element: HTMLElement): string | null {
    return element.getAttribute('data-state');
}

/** The bulk bar's count, or null while the bar is away. */
function selectedCount(): string | null {
    return screen.queryByTestId('bulk-selected-count')?.textContent ?? null;
}

async function openColumnPicker() {
    fireEvent.pointerDown(screen.getByRole('button', { name: 'Columns' }), {
        button: 0,
        ctrlKey: false,
    });

    return screen.findByRole('menu');
}

beforeEach(() => {
    viewport.isMobile = false;
    viewport.listWidth = 1100;
    localStorage.clear();
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-10-26T12:00:00'));
    // jsdom lays nothing out. With a box this tall the real virtualizer draws
    // every row, and hands its rows the props it hands them in a browser.
    vi.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockReturnValue(
        2000,
    );
});

afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('TransactionTable on the real table, desktop', () => {
    it('lists the rows newest first under a header per day, with no sortable heading', () => {
        renderTable();

        expect(
            screen
                .getAllByTestId('transaction-table-row')
                .map(
                    (row) =>
                        within(row).queryByText(/Coffee|Bakery|Salary/)
                            ?.textContent,
                ),
        ).toEqual(['Coffee', 'Bakery', 'Salary']);
        expect(screen.getAllByTestId('transaction-day-header')).toHaveLength(2);
        expect(
            screen
                .getAllByRole('columnheader')
                .flatMap((heading) => within(heading).queryAllByRole('button')),
        ).toHaveLength(0);
    });

    it('ticks a row: its checkbox, its highlight, the heading and the bar follow', () => {
        renderTable();

        expect(selectedCount()).toBeNull();

        fireEvent.click(rowCheckbox('Coffee'));

        expect(stateOf(rowCheckbox('Coffee'))).toBe('checked');
        expect(stateOf(rowOf('Coffee'))).toBe('selected');
        expect(stateOf(rowCheckbox('Bakery'))).toBe('unchecked');
        expect(stateOf(selectAll())).toBe('indeterminate');
        expect(selectedCount()).toBe('1');

        fireEvent.click(rowCheckbox('Coffee'));

        expect(stateOf(rowCheckbox('Coffee'))).toBe('unchecked');
        expect(stateOf(rowOf('Coffee'))).not.toBe('selected');
        expect(stateOf(selectAll())).toBe('unchecked');
        expect(selectedCount()).toBeNull();
    });

    it('ticks every row from the heading, and the heading reads checked only then', () => {
        renderTable();

        fireEvent.click(selectAll());

        expect(stateOf(selectAll())).toBe('checked');
        for (const description of ['Coffee', 'Bakery', 'Salary']) {
            expect(stateOf(rowCheckbox(description))).toBe('checked');
        }
        expect(selectedCount()).toBe('3');

        fireEvent.click(rowCheckbox('Salary'));

        expect(stateOf(selectAll())).toBe('indeterminate');
        expect(selectedCount()).toBe('2');

        fireEvent.click(selectAll());

        expect(stateOf(selectAll())).toBe('checked');

        fireEvent.click(selectAll());

        expect(stateOf(selectAll())).toBe('unchecked');
        expect(stateOf(rowCheckbox('Coffee'))).toBe('unchecked');
        expect(selectedCount()).toBeNull();
    });

    it("ticks a day's rows from its header, and the header follows the rows", () => {
        renderTable();

        const [today] = screen.getAllByTestId('transaction-day-header');
        fireEvent.click(within(today).getByRole('checkbox'));

        expect(stateOf(rowCheckbox('Coffee'))).toBe('checked');
        expect(stateOf(rowCheckbox('Bakery'))).toBe('checked');
        expect(stateOf(rowCheckbox('Salary'))).toBe('unchecked');
        expect(selectedCount()).toBe('2');

        fireEvent.click(rowCheckbox('Bakery'));

        expect(
            stateOf(
                within(
                    screen.getAllByTestId('transaction-day-header')[0],
                ).getByRole('checkbox'),
            ),
        ).toBe('indeterminate');
    });

    it('shows and hides a column from the picker, and keeps the choice', async () => {
        renderTable();

        expect(
            screen.queryByRole('columnheader', { name: 'Account' }),
        ).not.toBeNull();

        fireEvent.click(
            within(await openColumnPicker()).getByRole('menuitemcheckbox', {
                name: 'Account',
            }),
        );

        expect(
            screen.queryByRole('columnheader', { name: 'Account' }),
        ).toBeNull();
        expect(
            JSON.parse(
                localStorage.getItem('transactions-column-visibility') ?? '{}',
            ),
        ).toMatchObject({ account: false });
        expect(
            within(await openColumnPicker())
                .getByRole('menuitemcheckbox', { name: 'Account' })
                .getAttribute('aria-checked'),
        ).toBe('false');
    });

    it('shows a note under its description only while Notes is ticked', async () => {
        renderTable();

        expect(within(rowOf('Coffee')).queryByText('with Ana')).toBeNull();

        fireEvent.click(
            within(await openColumnPicker()).getByRole('menuitemcheckbox', {
                name: 'Notes',
            }),
        );

        expect(within(rowOf('Coffee')).queryByText('with Ana')).not.toBeNull();

        fireEvent.click(
            within(await openColumnPicker()).getByRole('menuitemcheckbox', {
                name: 'Notes',
            }),
        );

        expect(within(rowOf('Coffee')).queryByText('with Ana')).toBeNull();
    });

    it('opens the edit dialog on the row clicked', () => {
        renderTable();

        fireEvent.click(within(rowOf('Bakery')).getByText('Bakery'));

        expect(screen.getByTestId('editing').textContent).toBe('b');
    });
});

describe('TransactionTable on the real table, compact list', () => {
    beforeEach(() => {
        viewport.listWidth = 600;
    });

    it('ticks rows from their circles and the bar counts them', () => {
        renderTable();

        expect(screen.queryAllByTestId('transaction-table-row')).toHaveLength(
            0,
        );

        fireEvent.click(screen.getByRole('button', { name: 'Select Coffee' }));
        fireEvent.click(screen.getByRole('button', { name: 'Select Salary' }));

        expect(selectedCount()).toBe('2');
        expect(
            screen
                .getAllByTestId('transaction-list-row')
                .filter((row) => row.hasAttribute('data-selected')),
        ).toHaveLength(2);

        fireEvent.click(screen.getByRole('button', { name: 'Select Coffee' }));

        expect(selectedCount()).toBe('1');
    });
});
