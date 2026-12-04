import { type Features } from '@/types';
import { describe, expect, it } from 'vitest';
import {
    footerNavItems,
    getMainNavItems,
    getMobileLabel,
    getMobileNavItems,
    getMoreNavItems,
    getOrganizeNavItems,
    isMorePage,
    isNavItemActive,
    isSettingsPage,
} from './menu-item-provider';

const features = (overrides: Partial<Features> = {}) =>
    ({ cashflow: true, forecast: false, ...overrides }) as Features;

const mobileBar = (flags: Partial<Features>, locale: string) =>
    getMobileNavItems(getMainNavItems(features(flags), locale)).map(
        (item) => item.mobileTitle,
    );

const moreGroup = (flags: Partial<Features>) =>
    getMoreNavItems(getMainNavItems(features(flags), 'en')).map(
        (item) => item.id,
    );

describe('menu item provider', () => {
    it('does not include community in sidebar footer nav items', () => {
        expect(footerNavItems).not.toContainEqual(
            expect.objectContaining({ title: 'Community' }),
        );
    });

    it('leaves Forecast out with the flag off', () => {
        expect(
            getMainNavItems(features(), 'en').map((item) => item.title),
        ).toEqual([
            'Dashboard',
            'Cashflow',
            'Accounts',
            'Transactions',
            'Planning',
        ]);
    });

    it('puts Planning on the mobile bar and leaves Accounts to More (owner decision)', () => {
        expect(mobileBar({}, 'es')).toEqual([
            'Inicio',
            'Cashflow',
            'Movim.',
            'Plan',
        ]);
        expect(mobileBar({}, 'en')).toEqual([
            'Home',
            'Cashflow',
            'Movements',
            'Plan',
        ]);
    });

    it('reads the language from a regional locale', () => {
        expect(mobileBar({}, 'es-ES')).toEqual(mobileBar({}, 'es'));
        expect(mobileBar({}, 'es-MX')).toEqual(mobileBar({}, 'es'));
        expect(mobileBar({}, 'en-GB')).toEqual(mobileBar({}, 'en'));
        expect(getMobileLabel('more', 'es-MX')).toBe('Más');
    });

    it('falls back to English for a language without labels', () => {
        expect(mobileBar({}, 'de-DE')).toEqual([
            'Home',
            'Cashflow',
            'Movements',
            'Plan',
        ]);
        expect(getMobileLabel('more', 'de-DE')).toBe('More');
    });

    it('labels the mobile bar in French', () => {
        // The fork's own French labels, kept until the rename (sync adaptation).
        const bar = ['Accueil', 'Cashflow', 'Mouv.', 'Plan'];

        expect(mobileBar({}, 'fr')).toEqual(bar);
        expect(mobileBar({}, 'fr-FR')).toEqual(bar);
        expect(mobileBar({ forecast: true }, 'fr')).toEqual(bar);
        expect(mobileBar({ forecast: true }, 'fr-FR')).toEqual(bar);
        expect(getMobileLabel('more', 'fr')).toBe('Plus');
    });

    it('puts Forecast after Cashflow in the sidebar with the flag on', () => {
        const items = getMainNavItems(features({ forecast: true }), 'es');

        expect(items.map((item) => item.title)).toEqual([
            'Dashboard',
            'Cashflow',
            'Forecast',
            'Accounts',
            'Transactions',
            'Planning',
        ]);
    });

    it('keeps Forecast off the mobile bar with the flag on', () => {
        expect(mobileBar({ forecast: true }, 'es')).toEqual([
            'Inicio',
            'Cashflow',
            'Movim.',
            'Plan',
        ]);
        expect(mobileBar({ forecast: true }, 'en')).toEqual([
            'Home',
            'Cashflow',
            'Movements',
            'Plan',
        ]);
    });

    it('keeps Forecast off the French bar too', () => {
        expect(mobileBar({ forecast: true }, 'fr')).toEqual([
            'Accueil',
            'Cashflow',
            'Mouv.',
            'Plan',
        ]);
    });

    /*
     * The fork's Recurring item (sync adaptation): the four combinations of
     * the two flags, for the sidebar, the mobile bar and More. The bar keeps
     * the same four tabs in every one; Recurring stays in the sidebar and
     * opens from More, after Accounts and Forecast.
     */
    it.each([
        {
            flags: {},
            sidebar: [
                'Dashboard',
                'Cashflow',
                'Accounts',
                'Transactions',
                'Planning',
            ],
            bar: ['Accueil', 'Cashflow', 'Mouv.', 'Plan'],
            more: ['accounts'],
        },
        {
            flags: { recurringTransactions: true },
            sidebar: [
                'Dashboard',
                'Cashflow',
                'Accounts',
                'Transactions',
                'Planning',
                'Recurring',
            ],
            bar: ['Accueil', 'Cashflow', 'Mouv.', 'Plan'],
            more: ['accounts', 'recurring'],
        },
        {
            flags: { forecast: true },
            sidebar: [
                'Dashboard',
                'Cashflow',
                'Forecast',
                'Accounts',
                'Transactions',
                'Planning',
            ],
            bar: ['Accueil', 'Cashflow', 'Mouv.', 'Plan'],
            more: ['accounts', 'forecast'],
        },
        {
            flags: { forecast: true, recurringTransactions: true },
            sidebar: [
                'Dashboard',
                'Cashflow',
                'Forecast',
                'Accounts',
                'Transactions',
                'Planning',
                'Recurring',
            ],
            bar: ['Accueil', 'Cashflow', 'Mouv.', 'Plan'],
            more: ['accounts', 'forecast', 'recurring'],
        },
    ])(
        'lays out the sidebar, the mobile bar and More with $flags (sync adaptation)',
        ({ flags, sidebar, bar, more }) => {
            const items = getMainNavItems(features(flags), 'fr');

            expect(items.map((item) => item.title)).toEqual(sidebar);
            expect(mobileBar(flags, 'fr')).toEqual(bar);
            expect(getMoreNavItems(items).map((item) => item.id)).toEqual(more);
        },
    );

    it('moves Accounts into More, and Forecast after it with its flag', () => {
        expect(moreGroup({})).toEqual(['accounts']);
        expect(moreGroup({ forecast: true })).toEqual(['accounts', 'forecast']);
    });

    it('drops only the Cashflow tab without its flag, whatever the other two', () => {
        for (const flags of [
            {},
            { forecast: true },
            { recurringTransactions: true },
            { forecast: true, recurringTransactions: true },
        ]) {
            expect(mobileBar({ ...flags, cashflow: false }, 'en')).toEqual([
                'Home',
                'Movements',
                'Plan',
            ]);
            expect(moreGroup({ ...flags, cashflow: false })).toEqual(
                moreGroup(flags),
            );
        }
    });

    it('keeps the bar at four tabs plus More in every flag state', () => {
        for (const flags of [
            {},
            { forecast: true },
            { cashflow: false },
            // The fork's Recurring never takes a tab (sync adaptation).
            { recurringTransactions: true },
            { forecast: true, recurringTransactions: true },
        ]) {
            expect(
                getMobileNavItems(getMainNavItems(features(flags), 'en'))
                    .length,
            ).toBeLessThanOrEqual(4);
        }
    });

    it('lists the Organize pages, the categorization hub holding its three tabs', () => {
        const organize = getOrganizeNavItems();

        expect(organize.map((item) => item.title)).toEqual([
            'Categories, labels & rules',
            'Month in review',
        ]);
        expect(organize[0].children?.map((item) => item.title)).toEqual([
            'Categories',
            'Labels',
            'Rules',
        ]);
    });

    it('marks a hub active on any of its pages, and nothing else', () => {
        const [categorization, summaries] = getOrganizeNavItems();

        expect(
            isNavItemActive('/settings/automation-rules?x=1', categorization),
        ).toBe(true);
        expect(isNavItemActive('/settings/labels', categorization)).toBe(true);
        expect(isNavItemActive('/monthly-summary', summaries)).toBe(true);
        expect(
            isNavItemActive('/monthly-summary?month=2026-11', summaries),
        ).toBe(true);
        expect(isNavItemActive('/settings/appearance', categorization)).toBe(
            false,
        );
        expect(isNavItemActive('/settings/labelsx', categorization)).toBe(
            false,
        );
    });

    it('tells settings pages from the Organize pages that share /settings', () => {
        expect(isSettingsPage('/settings/appearance')).toBe(true);
        expect(isSettingsPage('/settings/billing')).toBe(true);
        expect(isSettingsPage('/settings/categories')).toBe(false);
        expect(isSettingsPage('/transactions')).toBe(false);
    });

    it("lights More on the pages only the sheet leads to and on settings, never on a tab's", () => {
        const everyFlag = { forecast: true, recurringTransactions: true };
        const lit = (url: string, flags: Partial<Features> = everyFlag) =>
            isMorePage(url, getMainNavItems(features(flags), 'en'));

        for (const url of [
            '/accounts',
            '/accounts/0194d20b-2b25-7000-8000-000000000001?period=1y',
            '/forecast',
            '/recurring',
            '/settings/categories',
            '/monthly-summary',
            '/settings/appearance',
        ]) {
            expect(lit(url), url).toBe(true);
        }
        for (const url of [
            '/dashboard',
            '/cashflow',
            '/transactions',
            '/budgets',
            '/budgets/0194d20b-2b25-7000-8000-000000000002',
        ]) {
            expect(lit(url), url).toBe(false);
        }
        // Accounts opens from More with or without Forecast.
        expect(lit('/accounts', {})).toBe(true);
        expect(lit('/budgets', {})).toBe(false);
    });
});
