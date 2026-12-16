import { type Account } from '@/types/account';
import { type Budget, type BudgetPeriod } from '@/types/budget';
import { type Transaction } from '@/types/transaction';
import { render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import BudgetShow from './show';

const page = vi.hoisted(() => ({ transactionShare: false }));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: { reload: vi.fn() },
    usePage: () => ({
        url: '/budgets/budget-1',
        props: { features: { transactionShare: page.transactionShare } },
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

describe('BudgetShow: the note on shared transactions', () => {
    afterEach(() => {
        page.transactionShare = false;
    });

    it("says the rows show the full charge when the row's account is shared", () => {
        renderWith({ account: account('account-1', 50) } as never, []);

        expect(screen.getByText(NOTE)).toBeTruthy();
    });

    it('says so for a share set on the row of an account all yours', () => {
        renderWith(
            {
                ownership_percentage: 50,
                account: account('account-1', 100),
            } as never,
            [account('account-1', 100)],
        );

        expect(screen.getByText(NOTE)).toBeTruthy();
    });

    it('says nothing for a row set to all yours on a shared account', () => {
        renderWith(
            {
                ownership_percentage: 100,
                account: account('account-1', 50),
            } as never,
            [account('account-1', 50)],
        );

        expect(screen.queryByText(NOTE)).toBeNull();
        expect(screen.getByTestId('transaction-list')).toBeTruthy();
    });

    it("reads the account's share from the page when the row comes without it", () => {
        renderWith({}, [account('account-1', 50)]);

        expect(screen.getByText(NOTE)).toBeTruthy();
    });

    it('says nothing when neither the row nor its account is shared', () => {
        renderWith({ account: account('account-1', 100) } as never, [
            account('account-1', 100),
        ]);

        expect(screen.queryByText(NOTE)).toBeNull();
        expect(screen.getByTestId('transaction-list')).toBeTruthy();
    });

    it('says nothing with the share flag on, since the rows show each share themselves', () => {
        page.transactionShare = true;

        renderWith(
            {
                ownership_percentage: 50,
                account: account('account-1', 50),
            } as never,
            [account('account-1', 50)],
        );

        expect(screen.queryByText(NOTE)).toBeNull();
        expect(screen.getByTestId('transaction-list')).toBeTruthy();
    });
});
