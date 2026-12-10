import { type ForecastAccountTab } from '@/types/forecast';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import {
    ForecastAccountTabs,
    ProjectionOnlyNote,
} from './forecast-account-tabs';

const { router, editor } = vi.hoisted(() => ({
    router: { visit: vi.fn() },
    editor: { current: null as { open: ReturnType<typeof vi.fn> } | null },
}));

vi.mock('@inertiajs/react', () => ({ router }));

vi.mock('@/components/forecast/forecast-editor', () => ({
    useForecastEditor: () => editor.current,
}));

vi.mock('@/hooks/use-locale', () => ({ useLocale: () => 'en' }));

vi.mock('@/hooks/use-format-amount', () => ({
    useFormatAmount: () => ({
        formatAmount: (amount: number) => `€${amount / 100}`,
    }),
}));

function account(
    overrides: Partial<ForecastAccountTab> & Pick<ForecastAccountTab, 'id'>,
): ForecastAccountTab {
    return {
        name: overrides.id,
        type: 'checking',
        currencyCode: 'EUR',
        projectionOnly: false,
        trend: null,
        hasAlert: false,
        ...overrides,
    };
}

const ACCOUNTS = [
    account({ id: 'payroll', name: 'Payroll', hasAlert: true }),
    account({ id: 'daily', name: 'Daily' }),
    account({
        id: 'savings',
        name: 'Savings box',
        type: 'savings',
        trend: { monthly: 12000, band: 1000, points: 12 },
    }),
    account({
        id: 'index',
        name: 'Index funds',
        type: 'investment',
        projectionOnly: true,
    }),
];

function trigger(): HTMLElement {
    return document.querySelector('[data-test="forecast-account-filter"]')!;
}

function openMenu(): HTMLElement {
    fireEvent.pointerDown(trigger(), { button: 0, ctrlKey: false });

    return screen.getByRole('menu');
}

function option(id: string): HTMLElement {
    return document.querySelector(`[data-test="forecast-tab-${id}"]`)!;
}

describe('ForecastAccountTabs', () => {
    beforeEach(() => {
        router.visit.mockClear();
        editor.current = null;
    });

    it('shows "All accounts" with how many accounts warn, and lists them grouped', () => {
        render(
            <ForecastAccountTabs
                accounts={ACCOUNTS}
                selectedId="all"
                horizon={12}
            />,
        );

        expect(trigger()).toHaveTextContent('All accounts1 warning');

        const menu = openMenu();
        expect(option('mine')).toHaveTextContent(
            'Available moneyPayroll, Daily, Savings box',
        );
        expect(option('mine')).toHaveAttribute('aria-checked', 'false');
        expect(option('all')).toHaveTextContent(
            'All accounts4 accounts · 1 with a warning',
        );
        expect(option('all')).toHaveAttribute('aria-checked', 'true');
        expect(within(menu).getByText('Your accounts')).toBeInTheDocument();
        expect(within(menu).getByText('Projection only')).toBeInTheDocument();
        expect(option('payroll')).toHaveTextContent('PayrollCheckingAlert');
        expect(
            within(option('payroll')).getByRole('img', {
                name: 'has a warning',
            }),
        ).toBeInTheDocument();
        expect(option('savings')).toHaveTextContent(
            'Savings · trend +€120/month',
        );
        expect(option('index')).toHaveTextContent(
            'Investment · projection only',
        );
        expect(
            document.querySelector('[data-test="forecast-choose-accounts"]'),
        ).toBeNull();
    });

    it('shows the selected account, with its warning dot, and marks it in the menu', () => {
        render(
            <ForecastAccountTabs
                accounts={ACCOUNTS}
                selectedId="payroll"
                horizon={6}
            />,
        );

        expect(trigger()).toHaveTextContent('Payroll');
        expect(
            within(trigger()).getByRole('img', { name: 'has a warning' }),
        ).toBeInTheDocument();
        expect(
            document.querySelector(
                '[data-test="forecast-account-filter-alerts"]',
            ),
        ).toBeNull();

        openMenu();
        expect(option('payroll')).toHaveAttribute('aria-checked', 'true');
        expect(option('all')).toHaveAttribute('aria-checked', 'false');

        fireEvent.click(option('payroll'));
        expect(router.visit).not.toHaveBeenCalled();
    });

    it('goes to the account picked, keeping the horizon and the scroll', () => {
        render(
            <ForecastAccountTabs
                accounts={ACCOUNTS}
                selectedId="all"
                horizon={3}
            />,
        );

        openMenu();
        fireEvent.click(option('daily'));

        expect(router.visit).toHaveBeenCalledWith(
            '/forecast?account=daily&horizon=3',
            { preserveScroll: true },
        );
    });

    it('opens the accounts editor from the menu when the forecast is editable', () => {
        editor.current = { open: vi.fn() };
        render(
            <ForecastAccountTabs
                accounts={ACCOUNTS.slice(0, 2)}
                selectedId="daily"
                horizon={12}
            />,
        );

        const menu = openMenu();
        expect(within(menu).queryByText('Projection only')).toBeNull();
        expect(option('all')).toHaveTextContent(
            '2 accounts · 1 with a warning',
        );

        fireEvent.click(
            document.querySelector('[data-test="forecast-choose-accounts"]')!,
        );

        expect(editor.current.open).toHaveBeenCalledWith({ kind: 'accounts' });
        expect(router.visit).not.toHaveBeenCalled();
    });
});

describe('"Available money" in the filter', () => {
    beforeEach(() => {
        editor.current = null;
    });

    it('names the accounts it counts and leads to them', () => {
        render(
            <ForecastAccountTabs
                accounts={ACCOUNTS}
                selectedId="mine"
                horizon={12}
            />,
        );

        expect(trigger()).toHaveTextContent(
            'Available money · Payroll, Daily, Savings box',
        );

        openMenu();
        expect(option('mine')).toHaveAttribute('aria-checked', 'true');

        fireEvent.click(option('all'));
        expect(router.visit.mock.calls.at(-1)?.[0]).toBe(
            '/forecast?account=all&horizon=12',
        );
    });

    it('caps the width of the trigger only where it names the accounts', () => {
        const { rerender } = render(
            <ForecastAccountTabs
                accounts={ACCOUNTS}
                selectedId="mine"
                horizon={12}
            />,
        );

        // The button never shrinks, so without a ceiling a long list of names
        // takes the whole row and leaves the note beside it a sliver.
        expect(trigger()).toHaveClass('max-w-[min(100%,36rem)]', 'shrink-0');
        expect(trigger()).not.toHaveClass('max-w-full');

        rerender(
            <ForecastAccountTabs
                accounts={ACCOUNTS}
                selectedId="payroll"
                horizon={12}
            />,
        );

        // One account's name is cut only where its container ends.
        expect(trigger()).toHaveClass('max-w-full');
        expect(trigger()).not.toHaveClass('max-w-[min(100%,36rem)]');
    });

    it('lists the options as blocks of the scrolling list, with the way to choose accounts outside it', () => {
        editor.current = { open: vi.fn() };
        render(
            <ForecastAccountTabs
                accounts={ACCOUNTS}
                selectedId="mine"
                horizon={12}
            />,
        );

        openMenu();
        const list = document.querySelector(
            '[data-test="forecast-account-menu-list"]',
        )!;

        // As flex items the options shrink to their `min-h-10` once the list
        // is taller than the screen, and a hint of several lines then spills
        // over the next option.
        expect(option('mine').parentElement).toBe(list);
        expect(list).toHaveClass('overflow-y-auto');
        expect(list).not.toHaveClass('flex');
        expect(list).not.toContainElement(
            document.querySelector('[data-test="forecast-choose-accounts"]'),
        );
    });

    it('is not offered when it would be the same as "All accounts"', () => {
        render(
            <ForecastAccountTabs
                accounts={ACCOUNTS.filter((account) => !account.projectionOnly)}
                selectedId="all"
                horizon={12}
            />,
        );

        openMenu();
        expect(option('mine')).toBeNull();
    });

    it('says which accounts it leaves out and why', () => {
        render(<ProjectionOnlyNote accounts={ACCOUNTS} />);

        expect(
            screen.getByText(
                'Index funds is projection-only and not counted as money you can spend.',
            ),
        ).toBeInTheDocument();
    });
});

describe('"Available money" with a name still encrypted on the device (sync adaptation)', () => {
    const encrypted = ACCOUNTS.map((item) =>
        item.id === 'daily' || item.id === 'index'
            ? { ...item, name: '' }
            : item,
    );

    it('labels it in the trigger and in the menu', () => {
        render(
            <ForecastAccountTabs
                accounts={encrypted}
                selectedId="mine"
                horizon={12}
            />,
        );

        expect(trigger()).toHaveTextContent(
            'Available money · Payroll, Encrypted account, Savings box',
        );

        openMenu();
        expect(option('mine')).toHaveTextContent(
            'Payroll, Encrypted account, Savings box',
        );
    });

    it('labels the account it shows', () => {
        render(
            <ForecastAccountTabs
                accounts={encrypted}
                selectedId="daily"
                horizon={12}
            />,
        );

        expect(trigger()).toHaveTextContent('Encrypted account');
    });

    it('labels it in the note of what it leaves out', () => {
        render(<ProjectionOnlyNote accounts={encrypted} />);

        expect(
            screen.getByText(
                'Encrypted account is projection-only and not counted as money you can spend.',
            ),
        ).toBeInTheDocument();
    });
});
