import { type ProjectionInput } from '@/lib/forecast/types';
import { type ForecastData, type ForecastGroup } from '@/types/forecast';
import { render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ForecastEstimateSheet } from './forecast-estimate-sheet';

const saveState = vi.hoisted(() => ({
    errors: {} as Record<string, string>,
}));

vi.mock('@/hooks/use-forecast-save', () => ({
    useForecastSave: () => ({
        save: vi.fn(),
        processing: false,
        errors: saveState.errors,
        clearErrors: vi.fn(),
    }),
}));

vi.mock(
    '@/actions/App/Http/Controllers/Forecast/ForecastEstimateController',
    () => ({
        store: () => ({ url: '/forecast/estimates', method: 'post' }),
    }),
);

vi.mock('@/lib/forecast/edits', () => ({
    accountMonths: () => [],
    estimateDeltas: () => ({}),
    estimateKind: () => 'expense',
    impactOn: () => null,
    withEstimateAmounts: (forecast: unknown) => forecast,
    withEstimateDeltas: (input: unknown) => input,
}));

vi.mock('@/hooks/use-locale', () => ({ useLocale: () => 'en' }));

// The sheet picks its side from the viewport (#1419): the desktop one here.
vi.mock('@/hooks/use-mobile', () => ({ useIsMobile: () => false }));

vi.mock('@/hooks/use-format-amount', () => ({
    useFormatAmount: () => ({
        formatAmount: (amount: number) => `€${amount / 100}`,
    }),
}));

vi.mock('@/components/ui/amount-input', () => ({
    AmountInput: ({ id }: { id: string }) => <input id={id} />,
}));

const forecast = {
    account: { id: 'checking', name: 'Checking', alertThreshold: null },
    currencyCode: 'EUR',
    months: [{ month: '2026-12' }],
    projection: [],
    today: '2026-12-03',
} as unknown as ForecastData;

const group = {
    key: 'groceries',
    name: 'Groceries',
    categoryId: 'category-1',
    items: [],
    estimate: { current: { planned: 30000 }, amounts: {} },
} as unknown as ForecastGroup;

function renderSheet() {
    render(
        <ForecastEstimateSheet
            forecast={forecast}
            projectionInput={{} as ProjectionInput}
            onClose={() => {}}
            group={group}
            month="2026-12"
        />,
    );
}

describe('ForecastEstimateSheet', () => {
    beforeEach(() => {
        saveState.errors = {};
    });

    it('shows the errors of the account, the category and the side, which have no field of their own', () => {
        saveState.errors = {
            account_id: 'The selected account is invalid.',
            category_id: 'The selected category is invalid.',
            kind: 'This category is on the other side of the forecast.',
        };

        renderSheet();

        expect(
            screen.getByText('The selected account is invalid.'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('The selected category is invalid.'),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'This category is on the other side of the forecast.',
            ),
        ).toBeInTheDocument();
    });

    it('still shows the errors of the amount and the month', () => {
        saveState.errors = {
            amount: 'The amount is too large.',
            month: 'This month can no longer be changed.',
        };

        renderSheet();

        expect(
            screen.getByText('The amount is too large.'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('This month can no longer be changed.'),
        ).toBeInTheDocument();
    });
});
