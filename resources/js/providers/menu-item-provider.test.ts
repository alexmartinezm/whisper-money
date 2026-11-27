import { type Features } from '@/types';
import { describe, expect, it } from 'vitest';
import {
    footerNavItems,
    getMainNavItems,
    getMobileNavItems,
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
            'Plan',
        ]);
        expect(mobileBar({}, 'en')).toEqual([
            'Home',
            'Cashflow',
            'Accounts',
            'Movements',
            'Plan',
        ]);
    });

    it('reads the language from a regional locale', () => {
        expect(mobileBar({}, 'es-ES')).toEqual(mobileBar({}, 'es'));
        expect(mobileBar({}, 'es-MX')).toEqual(mobileBar({}, 'es'));
        expect(mobileBar({}, 'en-GB')).toEqual(mobileBar({}, 'en'));
    });

    it('falls back to English for a language without labels', () => {
        expect(mobileBar({}, 'de-DE')).toEqual([
            'Home',
            'Cashflow',
            'Accounts',
            'Movements',
            'Plan',
        ]);
    });

    it('labels the mobile bar in French', () => {
        const flagOff = [
            'Accueil',
            'Trésorerie',
            'Comptes',
            'Opérations',
            'Plan',
        ];
        const flagOn = [
            'Accueil',
            'Trésorerie',
            'Prévision',
            'Opérations',
            'Plan',
        ];

        expect(mobileBar({}, 'fr')).toEqual(flagOff);
        expect(mobileBar({}, 'fr-FR')).toEqual(flagOff);
        expect(mobileBar({ forecast: true }, 'fr')).toEqual(flagOn);
        expect(mobileBar({ forecast: true }, 'fr-FR')).toEqual(flagOn);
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
            'Plan',
        ]);
        expect(mobileBar({ forecast: true }, 'en')).toEqual([
            'Home',
            'Cashflow',
            'Forecast',
            'Movements',
            'Plan',
        ]);
    });

    it('gives the French bar its Forecast label (sync adaptation)', () => {
        expect(mobileBar({ forecast: true }, 'fr')).toEqual([
            'Accueil',
            'Cashflow',
            'Prévision',
            'Mouv.',
            'Plan',
        ]);
    });

    /*
     * The fork's Recurring item (sync adaptation): the four combinations of
     * the two flags, for the sidebar and for the mobile bar. With both, the
     * bar keeps upstream's five items and Recurring moves to the user menu's
     * Organize list (use-user-menu-model.ts).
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
            bar: ['Accueil', 'Cashflow', 'Comptes', 'Mouv.', 'Plan'],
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
            bar: ['Accueil', 'Cashflow', 'Comptes', 'Mouv.', 'Plan', 'Récur.'],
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
            bar: ['Accueil', 'Cashflow', 'Prévision', 'Mouv.', 'Plan'],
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
            bar: ['Accueil', 'Cashflow', 'Prévision', 'Mouv.', 'Plan'],
        },
    ])(
        'lays out the sidebar and the mobile bar with $flags (sync adaptation)',
        ({ flags, sidebar, bar }) => {
            expect(
                getMainNavItems(features(flags), 'fr').map(
                    (item) => item.title,
                ),
            ).toEqual(sidebar);
            expect(mobileBar(flags, 'fr')).toEqual(bar);
        },
    );
});
