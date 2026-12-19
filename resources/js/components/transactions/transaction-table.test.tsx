import { type AppTable } from '@/lib/table-features';
import { type DecryptedTransaction } from '@/types/transaction';
import { type TransactionTableSource } from '@/types/transaction-table-source';
import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { TransactionTable } from './transaction-table';

vi.mock('@/hooks/use-locale', () => ({ useLocale: () => 'en-US' }));

vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<object>()),
    usePage: () => ({ props: { features: { transactionSplitting: true } } }),
}));

const viewport = vi.hoisted(() => ({ isMobile: false }));
vi.mock('@/hooks/use-mobile', () => ({ useIsMobile: () => viewport.isMobile }));

// The heavy pieces have tests of their own; here they only show what the
// shell hands them.
const handedDown = vi.hoisted(() => ({
    listRow: null as { showShare?: boolean } | null,
    rowActions: null as { onShare?: unknown } | null,
    onShareChange: undefined as unknown,
}));
vi.mock('@/components/transactions/responsive-transaction-table', () => ({
    ResponsiveTransactionTable: ({
        table,
        topRow,
        listRow,
        rowActions,
    }: {
        table: AppTable<DecryptedTransaction>;
        topRow?: React.ReactNode;
        listRow: { showShare?: boolean };
        rowActions: { onShare?: unknown };
    }) => (
        <div
            data-testid="table"
            ref={() => {
                handedDown.listRow = listRow;
                handedDown.rowActions = rowActions;
            }}
        >
            {topRow}
            {table.getRowModel().rows.map((row) => (
                <button key={row.id} onClick={() => row.toggleSelected()}>
                    tick {row.id}
                </button>
            ))}
        </div>
    ),
}));
vi.mock('@/components/transactions/bulk-actions-bar', () => ({
    BulkActionsBar: ({
        selectedCount,
        onRemoveAllLabels,
        onSelectAll,
        onShareChange,
    }: {
        selectedCount: number;
        onRemoveAllLabels: () => void;
        onSelectAll?: () => void;
        onShareChange?: unknown;
    }) => (
        <div
            ref={() => {
                handedDown.onShareChange = onShareChange;
            }}
        >
            <div data-testid="bulk-bar">{selectedCount} selected</div>
            <button onClick={onSelectAll}>select all matching</button>
            <button onClick={onRemoveAllLabels}>ask to remove labels</button>
        </div>
    ),
}));
vi.mock('@/components/transactions/transaction-filters', () => ({
    TransactionFilters: ({
        actions,
        trailing,
    }: {
        actions: React.ReactNode;
        trailing: React.ReactNode;
    }) => (
        <div data-testid="filters">
            <div data-testid="page-toolbar">{actions}</div>
            <div data-testid="filters-trailing">{trailing}</div>
        </div>
    ),
}));
const rowDialogs = vi.hoisted(() => ({
    latest: null as {
        onSplitChanged: () => void;
        editing: { canStartSplits: boolean; canShare: boolean };
    } | null,
}));
vi.mock('@/components/transactions/transaction-row-dialogs', () => ({
    TransactionRowDialogs: (props: {
        onSplitChanged: () => void;
        onRuleApplied: () => void;
        onDuplicated: () => void;
        editing: { canStartSplits: boolean; canShare: boolean };
    }) => {
        rowDialogs.latest = props;

        return (
            <>
                <button onClick={props.onRuleApplied}>rule applied</button>
                <button onClick={props.onDuplicated}>duplicated</button>
                <button onClick={props.onSplitChanged}>split changed</button>
            </>
        );
    },
}));
vi.mock('@/components/transactions/transaction-delete-dialogs', () => ({
    TransactionDeleteDialogs: () => null,
}));
vi.mock('@/components/transactions/transaction-columns', () => ({
    createTransactionColumns: () => [
        { id: 'description', accessorKey: 'description' },
    ],
}));

const ROWS = [
    { id: 'a', description: 'Coffee', transaction_date: '2026-10-01' },
    { id: 'b', description: 'Bakery', transaction_date: '2026-10-01' },
] as DecryptedTransaction[];

function source(
    overrides: Partial<TransactionTableSource> = {},
): TransactionTableSource {
    return {
        rows: ROWS,
        heldRows: ROWS,
        setRows: vi.fn(),
        isLoading: false,
        filters: {} as TransactionTableSource['filters'],
        onFiltersChange: vi.fn(),
        facets: [],
        daySummaryOf: () => ({ count: 0, total: { status: 'pending' } }),
        pagination: {
            displayedCount: 2,
            rowCountLabel: 'transactions loaded',
            hasMore: true,
            isLoadingMore: false,
            loadMore: vi.fn(),
            loadsOnScroll: false,
        },
        reload: vi.fn(),
        countMatching: vi.fn().mockResolvedValue(0),
        queryKey: 0,
        ...overrides,
    };
}

function renderTable(
    tableSource: TransactionTableSource,
    { hideShare = false } = {},
) {
    return render(
        <TransactionTable
            source={tableSource}
            hideShare={hideShare}
            categories={[]}
            accounts={[]}
            banks={[]}
            labels={[]}
            automationRules={[]}
            renderToolbar={({ columnPicker, clearSelection }) => (
                <>
                    <button onClick={clearSelection}>clear selection</button>
                    {columnPicker}
                </>
            )}
            topRow={<p>banner</p>}
            footerActions={<a href="/elsewhere">elsewhere</a>}
        />,
    );
}

describe('TransactionTable', () => {
    let observe: ReturnType<typeof vi.fn>;

    beforeEach(() => {
        observe = vi.fn();
        vi.stubGlobal(
            'IntersectionObserver',
            vi.fn(function () {
                return { observe, disconnect: vi.fn() };
            }),
        );
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        viewport.isMobile = false;
    });

    it('draws the source rows, the page toolbar, banner and footer', () => {
        renderTable(source());

        expect(screen.getByText('clear selection')).toBeTruthy();
        expect(screen.getByRole('button', { name: /columns/i })).toBeTruthy();
        expect(screen.getByText('banner')).toBeTruthy();
        expect(screen.getByText('tick a')).toBeTruthy();
        expect(screen.getByText('2 transactions loaded')).toBeTruthy();
        expect(screen.getByText('elsewhere')).toBeTruthy();
    });

    it('closes the filters toolbar with the column picker on desktop', () => {
        renderTable(source());

        expect(
            within(screen.getByTestId('filters-trailing')).getByRole('button', {
                name: /columns/i,
            }),
        ).toBeTruthy();
        expect(
            within(screen.getByTestId('page-toolbar')).queryByRole('button', {
                name: /columns/i,
            }),
        ).toBeNull();
    });

    it('hands the column picker to the page toolbar on a phone', () => {
        viewport.isMobile = true;
        renderTable(source());

        expect(
            within(screen.getByTestId('page-toolbar')).getByRole('button', {
                name: /columns/i,
            }),
        ).toBeTruthy();
        expect(screen.getByTestId('filters-trailing').textContent).toBe('');
    });

    it('offers splitting while the feature is on', () => {
        renderTable(source());

        expect(rowDialogs.latest?.editing.canStartSplits).toBe(true);
    });

    // Merging two ticked parts takes both rows away: the bar must not go on
    // counting ids that no longer exist.
    it('drops the ticked rows when a split or a merge replaces them', () => {
        const tableSource = source({ refreshRows: vi.fn() });
        renderTable(tableSource);

        fireEvent.click(screen.getByText('tick a'));
        fireEvent.click(screen.getByText('tick b'));
        expect(screen.getByTestId('bulk-bar').textContent).toBe('2 selected');

        act(() => rowDialogs.latest?.onSplitChanged());

        expect(screen.getByTestId('bulk-bar').textContent).toBe('0 selected');
        expect(tableSource.refreshRows).toHaveBeenCalledOnce();
        expect(tableSource.reload).not.toHaveBeenCalled();
    });

    it('draws the skeleton while the source loads', () => {
        renderTable(source({ isLoading: true }));

        expect(screen.queryByTestId('table')).toBeNull();
        expect(screen.queryByText('Load more')).toBeNull();
    });

    it('drops the ticked rows when the source starts a new query', () => {
        const first = source();
        const { rerender } = renderTable(first);

        fireEvent.click(screen.getByText('tick a'));
        expect(screen.getByTestId('bulk-bar').textContent).toBe('1 selected');

        rerender(
            <TransactionTable
                source={{ ...first, queryKey: 1 }}
                categories={[]}
                accounts={[]}
                banks={[]}
                labels={[]}
                automationRules={[]}
                renderToolbar={() => null}
            />,
        );

        expect(screen.getByTestId('bulk-bar').textContent).toBe('0 selected');
    });

    it('leaves the filters out with hideFilters, and needs no toolbar', () => {
        render(
            <TransactionTable
                source={source()}
                categories={[]}
                accounts={[]}
                banks={[]}
                labels={[]}
                automationRules={[]}
                hideFilters
            />,
        );

        expect(screen.queryByTestId('filters')).toBeNull();
        expect(screen.queryByRole('button', { name: /columns/i })).toBeNull();
        expect(screen.getByText('tick a')).toBeTruthy();
    });

    it('says how many rows are ticked, and draws its bar in the page layout when asked', () => {
        const onSelectionChange = vi.fn();
        const layout = document.createElement('div');
        layout.dataset.slot = 'sidebar-wrapper';
        document.body.append(layout);

        const { container } = render(
            <TransactionTable
                source={source()}
                categories={[]}
                accounts={[]}
                banks={[]}
                labels={[]}
                automationRules={[]}
                hideFilters
                portalBulkActionsBar
                onSelectionChange={onSelectionChange}
            />,
        );

        fireEvent.click(screen.getByText('tick a'));

        expect(onSelectionChange).toHaveBeenLastCalledWith(1);
        expect(within(layout).getByTestId('bulk-bar')).toBeTruthy();
        expect(within(container).queryByTestId('bulk-bar')).toBeNull();
        layout.remove();
    });

    it('lets the toolbar clear the ticked rows', () => {
        renderTable(source());

        fireEvent.click(screen.getByText('tick b'));
        act(() => fireEvent.click(screen.getByText('clear selection')));

        expect(screen.getByTestId('bulk-bar').textContent).toBe('0 selected');
    });

    it('asks before the bulk bar takes the labels off the ticked rows', () => {
        renderTable(source());

        fireEvent.click(screen.getByText('tick b'));

        expect(screen.queryByRole('alertdialog')).toBeNull();

        fireEvent.click(screen.getByText('ask to remove labels'));

        expect(
            within(screen.getByRole('alertdialog')).getByText(
                'Are you sure you want to remove every label from 1 transactions? This action cannot be undone.',
            ),
        ).toBeTruthy();
    });

    it('counts through the source before clearing every row of a select-all', async () => {
        const countMatching = vi.fn().mockResolvedValue(8350);
        renderTable(source({ countMatching, matchingFilters: {} }));

        fireEvent.click(screen.getByText('tick b'));
        fireEvent.click(screen.getByText('select all matching'));
        fireEvent.click(screen.getByText('ask to remove labels'));

        expect(
            await screen.findByText(
                'No filter is set: this removes every label from all your 8350 transactions. This action cannot be undone.',
            ),
        ).toBeTruthy();
    });

    it('loads more by itself only when the source pages that way', () => {
        const loadMore = vi.fn();
        const onScroll = source();
        onScroll.pagination = {
            ...onScroll.pagination,
            loadMore,
            loadsOnScroll: true,
        };

        const { unmount } = renderTable(source());
        expect(observe).not.toHaveBeenCalled();
        unmount();

        renderTable(onScroll);
        expect(observe).toHaveBeenCalledOnce();

        fireEvent.click(screen.getByText('Load more'));
        expect(loadMore).toHaveBeenCalledOnce();
    });

    it('fetches the rows again once a rule is applied to existing transactions', () => {
        const refreshRows = vi.fn();
        const reload = vi.fn();
        renderTable(source({ refreshRows, reload }));

        fireEvent.click(screen.getByText('rule applied'));

        expect(refreshRows).toHaveBeenCalledOnce();
        expect(reload).not.toHaveBeenCalled();
    });

    it('fetches the source rows again once a row is duplicated, never the whole page', () => {
        const reload = vi.fn();
        const pageReload = vi.fn();
        vi.stubGlobal('location', { ...window.location, reload: pageReload });
        renderTable(source({ reload }));

        fireEvent.click(screen.getByText('duplicated'));

        expect(reload).toHaveBeenCalledOnce();
        expect(pageReload).not.toHaveBeenCalled();
    });

    it('asks the server for the rows again after a split only when the source pages from it', () => {
        const refreshRows = vi.fn();
        const reload = vi.fn();
        const pageReload = vi.fn();
        vi.stubGlobal('location', { ...window.location, reload: pageReload });
        const { unmount } = renderTable(source({ refreshRows, reload }));

        fireEvent.click(screen.getByText('split changed'));

        expect(refreshRows).toHaveBeenCalledOnce();
        unmount();

        // Rows held in memory were already swapped in place; a budget's
        // would only come back once a queued job has linked the parts.
        renderTable(source({ reload }));
        fireEvent.click(screen.getByText('split changed'));

        expect(reload).not.toHaveBeenCalled();
        expect(pageReload).not.toHaveBeenCalled();
    });

    it('reloads the rows a source holds in memory once a rule is applied', () => {
        const reload = vi.fn();
        renderTable(source({ reload }));

        fireEvent.click(screen.getByText('rule applied'));

        expect(reload).toHaveBeenCalledOnce();
    });

    it('offers the share everywhere a row is edited', () => {
        renderTable(source());

        expect(rowDialogs.latest?.editing.canShare).toBe(true);
        expect(handedDown.rowActions?.onShare).toBeInstanceOf(Function);
        expect(handedDown.listRow?.showShare).toBe(true);
        expect(handedDown.onShareChange).toBeInstanceOf(Function);
    });

    it("hides the share on a widget's table", () => {
        renderTable(source(), { hideShare: true });

        expect(rowDialogs.latest?.editing.canShare).toBe(false);
        expect(handedDown.rowActions).not.toHaveProperty('onShare');
        expect(handedDown.listRow?.showShare).toBe(false);
        expect(handedDown.onShareChange).toBeUndefined();
    });
});
