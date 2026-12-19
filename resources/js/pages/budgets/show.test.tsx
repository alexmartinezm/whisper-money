import { type Account } from '@/types/account';
import { type Budget, type BudgetPeriod } from '@/types/budget';
import { type Transaction } from '@/types/transaction';
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import BudgetShow from './show';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: { reload: vi.fn() },
    usePage: () => ({
        url: '/budgets/budget-1',
        props: {},
    }),
}));

vi.mock('@/actions/App/Http/Controllers/BudgetController', () => ({
    index: () => ({ url: '/budgets' }),
    show: () => ({ url: '/budgets/budget-1' }),
}));

vi.mock('@/layouts/app/app-sidebar-layout', () => ({
    default: ({ children }: { children: React.ReactNode }) => (
        <div>{children}</div>
    ),
}));

vi.mock('@/components/mobile-back-button', () => ({
    MobileBackButton: () => null,
}));
vi.mock('@/components/budgets/budget-period-navigation', () => ({
    BudgetPeriodNavigation: () => null,
}));
vi.mock('@/components/budgets/budget-spending-chart', () => ({
    BudgetSpendingChart: () => null,
}));
vi.mock('@/components/budgets/edit-budget-dialog', () => ({
    EditBudgetDialog: () => null,
}));
vi.mock('@/components/budgets/archive-budget-dialog', () => ({
    ArchiveBudgetDialog: () => null,
}));
vi.mock('@/components/budgets/delete-budget-dialog', () => ({
    DeleteBudgetDialog: () => null,
}));
vi.mock('@/components/transactions/transaction-list', () => ({
    TransactionList: () => <div data-testid="transaction-list" />,
}));

const NOTE =
    'Each row shows the full amount charged by the bank. The totals above only count your share of the accounts you share with someone else.';

const budget = {
    id: 'budget-1',
    name: 'Groceries',
    archived_at: null,
    is_catch_all: false,
    categories: [],
    labels: [],
} as unknown as Budget;

function account(id: string, ownershipPercentage: number): Account {
    return { id, ownership_percentage: ownershipPercentage } as Account;
}

function renderWith(transaction: Partial<Transaction>, accounts: Account[]) {
    const currentPeriod = {
        id: 'period-1',
        processing_historical: false,
        budget_transactions: [
            {
                id: 'bt-1',
                transaction: {
                    id: 'tx-1',
                    account_id: 'account-1',
                    amount: -8400,
                    currency_code: 'EUR',
                    ownership_percentage: null,
                    ...transaction,
                },
            },
        ],
    } as unknown as BudgetPeriod;

    render(
        <BudgetShow
            budget={budget}
            currentPeriod={currentPeriod}
            previousPeriod={null}
            nextPeriod={null}
            is_planning_period={false}
            categories={[]}
            accounts={accounts}
            banks={[]}
            labels={[]}
            currencyCode="EUR"
        />,
    );
}

describe('BudgetShow: shared transactions', () => {
    it.each([
        ['a shared account', { account: account('account-1', 50) }, []],
        [
            'a share set on the row',
            {
                ownership_percentage: 50,
                account: account('account-1', 100),
            },
            [account('account-1', 100)],
        ],
        ['an account share read from the page', {}, [account('account-1', 50)]],
    ])(
        'lists the rows with no note on full amounts for %s, since each row shows its share',
        (_case, transaction, accounts) => {
            renderWith(transaction as never, accounts);

            expect(screen.queryByText(NOTE)).toBeNull();
            expect(screen.getByTestId('transaction-list')).toBeTruthy();
        },
    );
});
