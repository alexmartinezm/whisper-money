import type { Budget, BudgetPeriod } from '@/types/budget';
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
    BudgetSpendingChart: () => <div data-testid="spending-chart" />,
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

vi.mock('@/components/budgets/planning-period-allocation', () => ({
    PlanningPeriodAllocation: ({
        periodId,
        allocatedAmount,
    }: {
        periodId: string;
        allocatedAmount: number;
    }) => <div>{`plan ${periodId} at ${allocatedAmount}`}</div>,
}));

function renderPeriod(isPlanningPeriod: boolean) {
    render(
        <BudgetShow
            budget={
                {
                    id: 'budget-1',
                    name: 'Groceries',
                    archived_at: null,
                    is_catch_all: false,
                } as Budget
            }
            currentPeriod={
                {
                    id: 'period-1',
                    allocated_amount: 45000,
                    processing_historical: false,
                    budget_transactions: [],
                } as unknown as BudgetPeriod
            }
            previousPeriod={null}
            nextPeriod={null}
            is_planning_period={isPlanningPeriod}
            categories={[]}
            accounts={[]}
            banks={[]}
            labels={[]}
            currencyCode="EUR"
        />,
    );
}

describe('BudgetShow', () => {
    it('plans the next period instead of showing its empty activity', () => {
        renderPeriod(true);

        expect(screen.getByText('Planning next period')).toBeInTheDocument();
        expect(screen.getByText('plan period-1 at 45000')).toBeInTheDocument();
        expect(screen.queryByTestId('spending-chart')).toBeNull();
        expect(screen.queryByTestId('transaction-list')).toBeNull();
    });

    it('shows the activity of any other period', () => {
        renderPeriod(false);

        expect(screen.queryByText('Planning next period')).toBeNull();
        expect(screen.getByTestId('spending-chart')).toBeInTheDocument();
        expect(screen.getByTestId('transaction-list')).toBeInTheDocument();
    });
});
