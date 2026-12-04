import { type Features } from '@/types';
import { describe, expect, it } from 'vitest';
import {
    footerNavItems,
    getMainNavItems,
    getMobileLabel,
    getMobileNavItems,
    getMoreNavItems,
    getOrganizeNavItems,
    isNavItemActive,
    isSettingsPage,
} from './menu-item-provider';

const features = (overrides: Partial<Features> = {}) =>
    ({ cashflow: true, forecast: false, ...overrides }) as Features;

const mobileBar = (flags: Partial<Features>, locale: string) =>
    getMobileNavItems(getMainNavItems(features(flags), locale)).map(
        (item) => item.mobileTitle,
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

    it('keeps the mobile bar as it was with the flag off, Accounts included', () => {
        expect(mobileBar({}, 'es')).toEqual([
            'Inicio',
            'Cashflow',
            'Cuentas',
            'Movim.',
        ]);
        expect(mobileBar({}, 'en')).toEqual([
            'Home',
            'Cashflow',
            'Accounts',
            'Movements',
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
            'Accounts',
            'Movements',
        ]);
        expect(getMobileLabel('more', 'de-DE')).toBe('More');
    });

    it('labels the mobile bar in French', () => {
        // The fork's own French labels, kept until the rename (sync adaptation).
        const flagOff = ['Accueil', 'Cashflow', 'Comptes', 'Mouv.'];
        const flagOn = ['Accueil', 'Cashflow', 'Prévision', 'Mouv.'];

        expect(mobileBar({}, 'fr')).toEqual(flagOff);
        expect(mobileBar({}, 'fr-FR')).toEqual(flagOff);
        expect(mobileBar({ forecast: true }, 'fr')).toEqual(flagOn);
        expect(mobileBar({ forecast: true }, 'fr-FR')).toEqual(flagOn);
        expect(getMobileLabel('more', 'fr')).toBe('Plus');
    });

    it('puts Forecast after Cashflow with the flag on, in both the sidebar and the mobile bar', () => {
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

    it('swaps Accounts for Forecast in the mobile bar with the flag on', () => {
        expect(mobileBar({ forecast: true }, 'es')).toEqual([
            'Inicio',
            'Cashflow',
            'Previsión',
            'Movim.',
        ]);
        expect(mobileBar({ forecast: true }, 'en')).toEqual([
            'Home',
            'Cashflow',
            'Forecast',
            'Movements',
        ]);
    });

    it('gives the French bar its Forecast label (sync adaptation)', () => {
        expect(mobileBar({ forecast: true }, 'fr')).toEqual([
            'Accueil',
            'Cashflow',
            'Prévision',
            'Mouv.',
        ]);
    });

    /*
     * The fork's Recurring item (sync adaptation): the four combinations of
     * the two flags, for the sidebar, the mobile bar and More. The bar keeps
     * upstream's four tabs in every one; Recurring stays in the sidebar and
     * opens from More, after Planning and Accounts.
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
            bar: ['Accueil', 'Cashflow', 'Comptes', 'Mouv.'],
            more: ['budgets'],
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
            bar: ['Accueil', 'Cashflow', 'Comptes', 'Mouv.'],
            more: ['budgets', 'recurring'],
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
            bar: ['Accueil', 'Cashflow', 'Prévision', 'Mouv.'],
            more: ['budgets', 'accounts'],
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
            bar: ['Accueil', 'Cashflow', 'Prévision', 'Mouv.'],
            more: ['budgets', 'accounts', 'recurring'],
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

    it('moves Budgets into More, and Accounts after it once Forecast takes its tab', () => {
        const more = (flags: Partial<Features>) =>
            getMoreNavItems(getMainNavItems(features(flags), 'en')).map(
                (item) => item.id,
            );

        expect(more({})).toEqual(['budgets']);
        expect(more({ forecast: true })).toEqual(['budgets', 'accounts']);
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
            'Manage accounts',
        ]);
        expect(organize[0].children?.map((item) => item.title)).toEqual([
            'Categories',
            'Labels',
            'Rules',
        ]);
    });

    it('marks a hub active on any of its pages, and nothing else', () => {
        const [categorization, summaries, manageAccounts] =
            getOrganizeNavItems();

        expect(
            isNavItemActive('/settings/automation-rules?x=1', categorization),
        ).toBe(true);
        expect(isNavItemActive('/settings/labels', categorization)).toBe(true);
        expect(isNavItemActive('/monthly-summary', summaries)).toBe(true);
        expect(
            isNavItemActive('/monthly-summary?month=2026-11', summaries),
        ).toBe(true);
        expect(isNavItemActive('/settings/accounts', manageAccounts)).toBe(
            true,
        );
        expect(isNavItemActive('/settings/accounts', categorization)).toBe(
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
        expect(isSettingsPage('/settings/accounts')).toBe(false);
        expect(isSettingsPage('/transactions')).toBe(false);
    });
});
