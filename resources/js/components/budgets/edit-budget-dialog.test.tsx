import type { Budget } from '@/types/budget';
import type { Category } from '@/types/category';
import type { Label } from '@/types/label';
import { router } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { EditBudgetDialog } from './edit-budget-dialog';

vi.mock('@inertiajs/react', () => ({
    router: {
        patch: vi.fn(),
    },
}));

vi.mock('@/actions/App/Http/Controllers/BudgetController', () => ({
    update: () => ({ url: '/budgets/budget-1' }),
}));

vi.mock('@/components/ui/amount-input', () => ({
    AmountInput: ({
        value,
        onChange,
    }: {
        value: number;
        onChange: (value: number) => void;
    }) => (
        <input
            aria-label="Allocated Amount"
            value={value}
            onChange={(event) => onChange(Number(event.target.value))}
        />
    ),
}));

vi.mock('@/components/ui/multi-select', () => ({
    MultiSelect: ({
        id,
        options,
        selected,
        onChange,
    }: {
        id: string;
        options: { value: string; label: string }[];
        selected: string[];
        onChange: (value: string[]) => void;
    }) => (
        <>
            <button
                type="button"
                aria-label={id}
                onClick={() =>
                    onChange(id === 'categories' ? ['category-2'] : ['label-1'])
                }
            >
                {selected.join(',')}
            </button>
            {options.map((option) => (
                <span key={option.value} data-testid={`${id}-option`}>
                    {option.label}
                </span>
            ))}
        </>
    ),
}));

const categories = [
    { id: 'category-1', name: 'Food', color: 'blue', icon: 'Pizza' },
    { id: 'category-2', name: 'Travel', color: 'green', icon: 'Plane' },
] as Category[];
const labels = [{ id: 'label-1', name: 'Holiday', color: 'purple' }] as Label[];

function makeBudget(overrides: Partial<Budget> = {}): Budget {
    return {
        id: 'budget-1',
        user_id: 'user-1',
        name: 'Monthly budget',
        period_type: 'monthly',
        period_start_day: 1,
        categories: [categories[0]],
        labels: [],
        rollover_type: 'carry_over',
        expense_type: 'fixed',
        is_catch_all: false,
        created_at: '2026-05-26T00:00:00.000000Z',
        updated_at: '2026-05-26T00:00:00.000000Z',
        deleted_at: null,
        ...overrides,
    };
}

function renderDialog(
    budget: Budget = makeBudget(),
    regularAmount: number | undefined = undefined,
    offered: Label[] = labels,
) {
    render(
        <EditBudgetDialog
            budget={budget}
            currentPeriod={{
                allocated_amount: 10000,
                regular_allocated_amount: regularAmount,
            }}
            categories={categories}
            labels={offered}
            open={true}
            onOpenChange={vi.fn()}
        />,
    );
}

describe('EditBudgetDialog', () => {
    it('explains locked budget period and carry-over fields', () => {
        renderDialog();

        expect(
            screen.getByText(
                'Period and carry-over settings cannot be changed after a budget is created because budgets are calculated historically. If you need different settings, delete this budget and create a new one.',
            ),
        ).toBeInTheDocument();
    });

    it('submits replacement tracking and leaves an untouched amount out', () => {
        renderDialog();

        fireEvent.click(screen.getByLabelText('categories'));
        fireEvent.click(screen.getByLabelText('labels'));
        fireEvent.click(screen.getByRole('button', { name: 'Save Changes' }));

        expect(router.patch).toHaveBeenLastCalledWith(
            '/budgets/budget-1',
            {
                name: 'Monthly budget',
                period_type: 'monthly',
                period_start_day: 1,
                rollover_type: 'carry_over',
                category_ids: ['category-2'],
                label_ids: ['label-1'],
                expense_type: 'fixed',
            },
            expect.any(Object),
        );
    });

    it('leaves out the lists the user did not touch', () => {
        renderDialog();

        fireEvent.change(screen.getByLabelText('Budget Name'), {
            target: { value: 'Renamed' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Save Changes' }));

        const renamed = vi.mocked(router.patch).mock.lastCall?.[1];
        expect(renamed).toHaveProperty('name', 'Renamed');
        expect(renamed).not.toHaveProperty('category_ids');
        expect(renamed).not.toHaveProperty('label_ids');
    });

    it('sends only the list the user changed', () => {
        renderDialog();

        fireEvent.click(screen.getByLabelText('labels'));
        fireEvent.click(screen.getByRole('button', { name: 'Save Changes' }));

        const labelled = vi.mocked(router.patch).mock.lastCall?.[1];
        expect(labelled).toHaveProperty('label_ids', ['label-1']);
        expect(labelled).not.toHaveProperty('category_ids');
    });

    it('edits the regular amount on a period that holds one of its own', () => {
        renderDialog(makeBudget(), 5000);

        const amount = screen.getByLabelText('Allocated Amount');
        expect(amount).toHaveValue('5000');
        fireEvent.change(amount, { target: { value: '6000' } });
        fireEvent.click(screen.getByRole('button', { name: 'Save Changes' }));

        expect(router.patch).toHaveBeenLastCalledWith(
            '/budgets/budget-1',
            expect.objectContaining({ allocated_amount: 6000 }),
            expect.any(Object),
        );
    });

    it('does not save a budget that would track nothing', () => {
        vi.mocked(router.patch).mockClear();
        renderDialog(makeBudget({ categories: [] }));

        fireEvent.click(screen.getByRole('button', { name: 'Save Changes' }));

        expect(router.patch).not.toHaveBeenCalled();
        expect(
            screen.getByText('You must select at least one category or label.'),
        ).toBeInTheDocument();
    });

    it('offers no archived label, except one the budget already tracks', () => {
        const archived = (id: string, name: string) =>
            ({
                id,
                name,
                color: 'red',
                archived_at: '2026-02-01T00:00:00Z',
            }) as Label;
        const oldFlat = archived('label-old', 'Old flat');

        renderDialog(makeBudget({ labels: [oldFlat] }), undefined, [
            ...labels,
            oldFlat,
            archived('label-gone', 'Gone'),
        ]);

        expect(
            screen
                .getAllByTestId('labels-option')
                .map((option) => option.textContent),
        ).toEqual(['Holiday', 'Old flat']);
        expect(screen.getByLabelText('labels')).toHaveTextContent('label-old');
    });

    it('sends neither tracking nor an expense type for a catch-all budget', () => {
        renderDialog(makeBudget({ is_catch_all: true, categories: [] }));
        fireEvent.click(screen.getByRole('button', { name: 'Save Changes' }));

        const sent = vi.mocked(router.patch).mock.lastCall?.[1];
        expect(sent).not.toHaveProperty('category_ids');
        expect(sent).not.toHaveProperty('label_ids');
        expect(sent).not.toHaveProperty('expense_type');
    });

    it('shows the budget expense type', () => {
        renderDialog();

        expect(screen.getByLabelText('Expense Type')).toHaveTextContent(
            'Fixed expense',
        );
    });

    it('does not offer an expense type for a catch-all budget', () => {
        renderDialog(makeBudget({ is_catch_all: true }));

        expect(screen.queryByLabelText('Expense Type')).not.toBeInTheDocument();
    });

    it('hides the start day of a quarterly budget, which follows the calendar', () => {
        renderDialog(
            makeBudget({ period_type: 'quarterly', period_start_day: 1 }),
        );

        expect(screen.getByLabelText('Period Type')).toHaveTextContent(
            'Quarterly',
        );
        expect(screen.queryByLabelText(/Start Day/)).not.toBeInTheDocument();
    });
});
