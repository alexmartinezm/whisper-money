import { index as transactionsIndex } from '@/routes/transactions';

/**
 * The transactions list filtered to what has no category, for the forecast
 * review's notice: the days and accounts its count read, and nothing else.
 *
 * Upstream's file also serves the uncategorized toast and the dashboard's
 * "Finish setting up" card, which came with its onboarding (#1401) and are
 * not on this fork; their `monthInProgress` range, which read the browser's
 * clock, is left out with them (sync adaptation).
 */
export function categorizeHref({
    period,
    accountIds = [],
}: {
    /** The days the count read, `Y-m-d`: the forecast review counts three months. */
    period?: { from: string; to: string };
    /** Only these accounts, when the count read only them. */
    accountIds?: string[];
} = {}): string {
    const range = period ? { date_from: period.from, date_to: period.to } : {};
    const accounts =
        accountIds.length > 0 ? { account_ids: accountIds.join(',') } : {};

    return transactionsIndex({
        query: { category_ids: 'uncategorized', ...range, ...accounts },
    }).url;
}
