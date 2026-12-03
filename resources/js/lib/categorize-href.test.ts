import { describe, expect, it } from 'vitest';
import { categorizeHref } from './categorize-href';

describe('categorizeHref (sync adaptation)', () => {
    it('opens the uncategorized transactions of the days and accounts the count read', () => {
        const url = new URL(
            categorizeHref({
                period: { from: '2026-08-01', to: '2026-10-31' },
                accountIds: ['checking', 'savings'],
            }),
            'https://example.test',
        );

        expect(url.pathname).toBe('/transactions');
        expect(Object.fromEntries(url.searchParams)).toEqual({
            category_ids: 'uncategorized',
            date_from: '2026-08-01',
            date_to: '2026-10-31',
            account_ids: 'checking,savings',
        });
    });

    it('opens every uncategorized transaction without a period or accounts', () => {
        const url = new URL(categorizeHref(), 'https://example.test');

        expect(Object.fromEntries(url.searchParams)).toEqual({
            category_ids: 'uncategorized',
        });
    });
});
