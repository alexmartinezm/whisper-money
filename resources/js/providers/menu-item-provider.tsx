import { index as accountsIndex } from '@/actions/App/Http/Controllers/AccountController';
import { index as budgetsIndex } from '@/actions/App/Http/Controllers/BudgetController';
import { index as forecastIndex } from '@/actions/App/Http/Controllers/ForecastController';
import { index as recurringIndex } from '@/actions/App/Http/Controllers/RecurringSeriesController';
import { index as automationRulesIndex } from '@/actions/App/Http/Controllers/Settings/AutomationRuleController';
import { index as categoriesIndex } from '@/actions/App/Http/Controllers/Settings/CategoryController';
import { index as labelsIndex } from '@/actions/App/Http/Controllers/Settings/LabelController';
import { index as transactionsIndex } from '@/actions/App/Http/Controllers/TransactionController';
import { resolveUrl } from '@/lib/utils';
import { cashflow, dashboard } from '@/routes';
import { index as monthlySummaryIndex } from '@/routes/monthly-summary';
import { Features, NavItem } from '@/types';
import {
    ChartSpline,
    CreditCard,
    FileText,
    Layers,
    LayoutGrid,
    PiggyBank,
    Receipt,
    Repeat,
    TrendingUp,
} from 'lucide-react';

const mobileLabels: Record<string, Record<string, string>> = {
    en: {
        dashboard: 'Home',
        cashflow: 'Cashflow',
        forecast: 'Forecast',
        accounts: 'Accounts',
        transactions: 'Movements',
        budgets: 'Plan',
        recurring: 'Recur.',
        more: 'More',
    },
    es: {
        dashboard: 'Inicio',
        cashflow: 'Cashflow',
        forecast: 'Previsión',
        accounts: 'Cuentas',
        transactions: 'Movim.',
        budgets: 'Plan',
        recurring: 'Recur.',
        more: 'Más',
    },
    fr: {
        dashboard: 'Accueil',
        cashflow: 'Cashflow',
        forecast: 'Prévision',
        accounts: 'Comptes',
        transactions: 'Mouv.',
        budgets: 'Plan',
        recurring: 'Récur.',
        more: 'Plus',
    },
};

/**
 * Looked up by the language subtag, so a regional tag (`es-MX`, `fr-FR`) still
 * finds its labels; an unknown language falls back to English.
 */
export function getMobileLabel(key: string, locale: string): string {
    const language = locale.split(/[-_]/)[0].toLowerCase();

    return (mobileLabels[language] ?? mobileLabels['en'])[key];
}

export function getMainNavItems(features: Features, locale: string): NavItem[] {
    const items: NavItem[] = [
        {
            type: 'nav-item',
            id: 'dashboard',
            title: 'Dashboard',
            mobileTitle: getMobileLabel('dashboard', locale),
            href: dashboard(),
            icon: LayoutGrid,
        },
    ];

    if (features.cashflow) {
        items.push({
            type: 'nav-item',
            id: 'cashflow',
            title: 'Cashflow',
            mobileTitle: getMobileLabel('cashflow', locale),
            href: cashflow(),
            icon: TrendingUp,
        });
    }

    if (features.forecast) {
        items.push({
            type: 'nav-item',
            id: 'forecast',
            title: 'Forecast',
            mobileTitle: getMobileLabel('forecast', locale),
            href: forecastIndex(),
            icon: ChartSpline,
            // Off the bar (owner decision, 2026-12-04): it opens from More.
            mobile: false,
        });
    }

    items.push(
        {
            type: 'nav-item',
            id: 'accounts',
            title: 'Accounts',
            mobileTitle: getMobileLabel('accounts', locale),
            href: accountsIndex(),
            icon: CreditCard,
            description: 'Balances and net worth',
            // Planning takes its place in the mobile bar (owner decision,
            // 2026-12-04): the accounts open from More in every flag state,
            // and stay on the dashboard's account cards.
            mobile: false,
        },
        {
            type: 'nav-item',
            id: 'transactions',
            title: 'Transactions',
            mobileTitle: getMobileLabel('transactions', locale),
            href: transactionsIndex(),
            icon: Receipt,
        },
        {
            type: 'nav-item',
            id: 'budgets',
            title: 'Planning',
            mobileTitle: getMobileLabel('budgets', locale),
            href: budgetsIndex(),
            icon: PiggyBank,
            description: 'Spending limits and savings goals',
        },
    );

    if (features.recurringTransactions) {
        items.push({
            type: 'nav-item',
            id: 'recurring',
            title: 'Recurring',
            mobileTitle: getMobileLabel('recurring', locale),
            href: recurringIndex(),
            icon: Repeat,
            // The bar keeps upstream's four tabs and More in every flag
            // state: Recurring opens from More, after Accounts and Forecast
            // (sync adaptation, until the fork's recurring model retires).
            mobile: false,
        });
    }

    return items;
}

/** The mobile bottom bar: the main items, less those kept off it. */
export function getMobileNavItems(items: NavItem[]): NavItem[] {
    return items.filter((item) => item.mobile !== false);
}

/**
 * The main items the bottom bar leaves out, which open More instead: Accounts
 * first, then Forecast and the fork's Recurring, each when its flag is on.
 */
export function getMoreNavItems(items: NavItem[]): NavItem[] {
    const kept = items.filter((item) => item.mobile === false);

    return [
        ...kept.filter((item) => item.id === 'accounts'),
        ...kept.filter((item) => item.id !== 'accounts'),
    ];
}

/**
 * The second level: pages people set up once in a while rather than every
 * day. The user menu and the phone's More sheet list them under "Organize"
 * from this one list, so the two never disagree.
 * Titles are translation keys, translated where they are rendered.
 */
export function getOrganizeNavItems(): NavItem[] {
    return [
        {
            type: 'nav-item',
            id: 'categorization',
            title: 'Categories, labels & rules',
            href: categoriesIndex(),
            icon: Layers,
            description:
                'Categories, labels and the rules that file your transactions',
            children: [
                {
                    type: 'nav-item',
                    id: 'categories',
                    title: 'Categories',
                    href: categoriesIndex(),
                },
                {
                    type: 'nav-item',
                    id: 'labels',
                    title: 'Labels',
                    href: labelsIndex(),
                },
                {
                    type: 'nav-item',
                    id: 'automation-rules',
                    title: 'Rules',
                    href: automationRulesIndex(),
                },
            ],
        },
        {
            type: 'nav-item',
            id: 'monthly-summaries',
            // The fork's on-demand page (sync adaptation): upstream's
            // "Monthly summaries" list does not exist here.
            title: 'Month in review',
            href: monthlySummaryIndex(),
            icon: FileText,
        },
    ];
}

/** Whether the page at `url` is the item's page or one under it. */
export function isNavItemActive(url: string, item: NavItem): boolean {
    const path = url.split(/[?#]/)[0];
    const candidates = [item, ...(item.children ?? [])].map((candidate) =>
        resolveUrl(candidate.href),
    );

    return candidates.some(
        (href) => path === href || path.startsWith(`${href}/`),
    );
}

export const footerNavItems: NavItem[] = [];

/** A settings page, the Organize pages that still live under /settings aside. */
export function isSettingsPage(url: string): boolean {
    return (
        url.startsWith('/settings/') &&
        !getOrganizeNavItems().some((item) => isNavItemActive(url, item))
    );
}

/**
 * Whether More is lit: the page at `url` is one only the sheet leads to (a
 * Money or Organize page, or one under it) or a settings page.
 */
export function isMorePage(url: string, mainItems: NavItem[]): boolean {
    return (
        [...getMoreNavItems(mainItems), ...getOrganizeNavItems()].some((item) =>
            isNavItemActive(url, item),
        ) || isSettingsPage(url)
    );
}
