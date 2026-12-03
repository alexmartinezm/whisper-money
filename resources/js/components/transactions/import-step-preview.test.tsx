import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { ImportStepPreview } from './import-step-preview';

vi.mock('@/contexts/privacy-mode-context', () => ({
    usePrivacyMode: () => ({ isPrivacyModeEnabled: false }),
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { locale: 'en' } }),
}));

function renderPreview(currencyCode: string, rowCurrency?: string | null) {
    render(
        <ImportStepPreview
            transactions={[
                {
                    transaction_date: '2026-03-01',
                    description: 'Coffee',
                    amount: -450,
                    balance: 10_000,
                    currency_code: rowCurrency,
                    selected: true,
                },
            ]}
            currencyCode={currencyCode}
            accountId=""
            onConfirm={vi.fn()}
            onBack={vi.fn()}
            onSelectionChange={vi.fn()}
            onSelectAll={vi.fn()}
            isImporting={false}
        />,
    );
}

describe('ImportStepPreview', () => {
    it("draws a row's amount and balance in the row's own currency", () => {
        renderPreview('EUR', 'USD');

        expect(screen.getByText(/\$4\.50/)).not.toBeNull();
        expect(screen.getByText(/\$100\.00/)).not.toBeNull();
        expect(screen.queryByText(/€/)).toBeNull();
    });

    it("draws a row without a currency in the account's", () => {
        renderPreview('EUR');

        expect(screen.getByText(/€4\.50/)).not.toBeNull();
    });
});
