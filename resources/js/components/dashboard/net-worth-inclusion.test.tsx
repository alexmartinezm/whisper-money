import { type NetWorthEvolutionData } from '@/hooks/use-dashboard-data';
import { type DashboardProps } from '@/types/dashboard';
import {
    act,
    fireEvent,
    render,
    screen,
    waitFor,
} from '@testing-library/react';
import { type ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { NetWorthChart } from './net-worth-chart';
import { AccountBalancesWidget } from './widgets/account-balances-widget';

interface VisitOptions {
    async?: boolean;
    onSuccess: () => void;
    onFinish?: (visit: { interrupted: boolean }) => void;
}

const { patch, refreshShownPage, fetchJson } = vi.hoisted(() => ({
    patch: vi.fn(),
    refreshShownPage: vi.fn(),
    fetchJson: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({
        props: { locale: 'en-US', auth: { user: { currency_code: 'EUR' } } },
    }),
    Deferred: ({ children }: { children: ReactNode }) => children,
    Link: ({ children }: { children: ReactNode }) => <a>{children}</a>,
    router: { patch, reload: vi.fn() },
}));

vi.mock('@/actions/App/Http/Controllers/AccountController', () => ({
    show: { url: (id: string) => `/accounts/${id}` },
    reorder: { url: () => '/accounts/reorder' },
    updateVisibility: { url: (id: string) => `/accounts/${id}/visibility` },
    updateNetWorthInclusion: {
        url: (id: string) => `/accounts/${id}/net-worth-inclusion`,
    },
}));
vi.mock(
    '@/actions/App/Http/Controllers/Settings/NetWorthChartLoanPreferenceController',
    () => ({ update: { url: () => '/settings/loans' } }),
);
vi.mock(
    '@/actions/App/Http/Controllers/Settings/NetWorthChartRealEstatePreferenceController',
    () => ({ update: { url: () => '/settings/real-estate' } }),
);

vi.mock('@/lib/offline/install-offline-page-cache', () => ({
    refreshShownPage,
}));
vi.mock('@/lib/fetch-json', () => ({ fetchJson }));
vi.mock('@/hooks/use-mobile', () => ({ useIsMobile: () => false }));
vi.mock('@/contexts/privacy-mode-context', () => ({
    PrivacyRevealScope: ({ children }: { children: ReactNode }) => children,
}));
vi.mock('@/components/dashboard/account-balance-card', () => ({
    AccountBalanceCard: ({ account }: { account: { id: string } }) => (
        <div data-testid={`card-${account.id}`} />
    ),
}));
vi.mock('@/components/ui/amount-display', () => ({
    AmountDisplay: ({ amountInCents }: { amountInCents: number }) => (
        <span data-testid="amount">{amountInCents}</span>
    ),
}));
vi.mock('@/components/privacy-reveal-button', () => ({
    PrivacyRevealButton: () => null,
}));
vi.mock('@/components/charts', () => ({
    ChartGranularityToggle: ({
        onValueChange,
    }: {
        onValueChange: (value: string) => void;
    }) => <button onClick={() => onValueChange('daily')}>Daily</button>,
    ChartSettingsPopover: () => null,
    ChartViewToggle: () => null,
    MoMChart: () => null,
    MoMPercentChart: () => null,
}));
vi.mock('@/components/ui/stacked-bar-chart', () => ({
    StackedBarChart: () => null,
}));
vi.mock('@/components/ui/stacked-area-chart', () => ({
    StackedAreaChart: () => null,
}));

type AccountOverrides = Partial<NetWorthEvolutionData['accounts'][string]>;

function evolution(
    accounts: Record<string, AccountOverrides>,
    balances: Record<string, number>,
): NetWorthEvolutionData {
    return {
        currency_code: 'EUR',
        accounts: Object.fromEntries(
            Object.entries(accounts).map(([id, overrides]) => [
                id,
                {
                    id,
                    name: id,
                    type: 'checking',
                    currency_code: 'EUR',
                    bank: { id: 'bank', user_id: null, name: 'B', logo: null },
                    banking_connection_id: null,
                    tracked_since: '2026-10-01',
                    ...overrides,
                },
            ]),
        ),
        data: [
            { month: '2026-10', ...balances },
            { month: '2026-11', ...balances },
        ],
    };
}

const BALANCES = { main: 100000, second: 25000 };

beforeEach(() => {
    vi.resetAllMocks();
});

describe('NetWorthChart', () => {
    function total(): string | null {
        return screen.getAllByTestId('amount')[0].textContent;
    }

    it('leaves an account out of the total until it is included again', () => {
        const { rerender } = render(
            <NetWorthChart
                data={evolution(
                    { main: {}, second: { include_in_net_worth: false } },
                    BALANCES,
                )}
            />,
        );
        expect(total()).toBe('100000');

        rerender(
            <NetWorthChart
                data={evolution({ main: {}, second: {} }, BALANCES)}
            />,
        );
        expect(total()).toBe('125000');
    });

    it('says how many hidden accounts the total still counts', () => {
        render(
            <NetWorthChart
                data={evolution(
                    { main: {}, second: { hidden_on_dashboard: true } },
                    BALANCES,
                )}
            />,
        );

        expect(
            screen.getByText('Includes 1 hidden account'),
        ).toBeInTheDocument();
    });

    it('says it in the daily view too', async () => {
        fetchJson.mockResolvedValueOnce({
            ...evolution({ main: {}, second: {} }, BALANCES),
            data: [{ date: '2026-11-24', main: 100000, second: 26000 }],
        });
        render(
            <NetWorthChart
                data={evolution(
                    { main: {}, second: { hidden_on_dashboard: true } },
                    BALANCES,
                )}
            />,
        );
        fireEvent.click(screen.getByText('Daily'));
        await waitFor(() => expect(total()).toBe('126000'));

        expect(
            screen.getByText('Includes 1 hidden account'),
        ).toBeInTheDocument();
    });

    it('asks for the daily figures again once the monthly ones change', async () => {
        const daily = (balances: Record<string, number>) => ({
            ...evolution({ main: {}, second: {} }, balances),
            data: [{ date: '2026-11-24', ...balances }],
        });
        fetchJson.mockResolvedValueOnce(daily(BALANCES));
        const { rerender } = render(
            <NetWorthChart
                data={evolution({ main: {}, second: {} }, BALANCES)}
            />,
        );
        fireEvent.click(screen.getByText('Daily'));
        await waitFor(() => expect(total()).toBe('125000'));

        fetchJson.mockResolvedValueOnce(daily({ main: 90000 }));
        rerender(
            <NetWorthChart
                data={evolution(
                    { main: {}, second: { include_in_net_worth: false } },
                    BALANCES,
                )}
            />,
        );

        await waitFor(() => expect(total()).toBe('90000'));
        expect(fetchJson).toHaveBeenCalledTimes(2);
    });

    it('ignores daily figures asked for before the monthly ones changed', async () => {
        const daily = (main: number) => ({
            ...evolution({ main: {} }, { main }),
            data: [{ date: '2026-11-24', main }],
        });
        let answerFirst: (data: unknown) => void = () => {};
        fetchJson.mockReturnValueOnce(
            new Promise((resolve) => {
                answerFirst = resolve;
            }),
        );
        fetchJson.mockResolvedValueOnce(daily(90000));
        const { rerender } = render(
            <NetWorthChart data={evolution({ main: {} }, { main: 1 })} />,
        );
        fireEvent.click(screen.getByText('Daily'));

        rerender(<NetWorthChart data={evolution({ main: {} }, { main: 2 })} />);
        await waitFor(() => expect(total()).toBe('90000'));
        await act(async () => answerFirst(daily(70000)));

        expect(total()).toBe('90000');
    });
});

describe('AccountBalancesWidget', () => {
    function widget(accounts: Record<string, AccountOverrides>) {
        return (
            <AccountBalancesWidget
                data={
                    {
                        netWorthEvolution: evolution(accounts, BALANCES),
                    } as unknown as DashboardProps
                }
                size={{ width: '1/1', height: 'a' }}
            />
        );
    }

    function openManager() {
        fireEvent.click(screen.getByRole('button', { name: 'Edit accounts' }));
    }

    function lastVisit(): VisitOptions {
        return patch.mock.lastCall?.[2] as VisitOptions;
    }

    it('sends the switch and refreshes the net worth and the stored pages', () => {
        const { rerender } = render(widget({ main: {} }));
        openManager();
        fireEvent.click(
            screen.getByRole('button', { name: 'Exclude from net worth' }),
        );

        expect(patch).toHaveBeenCalledWith(
            '/accounts/main/net-worth-inclusion',
            { include_in_net_worth: false },
            expect.objectContaining({ only: ['netWorthEvolution'] }),
        );
        expect(
            screen.getByRole('button', { name: 'Include in net worth' }),
        ).toHaveAttribute('aria-pressed', 'false');
        expect(refreshShownPage).not.toHaveBeenCalled();

        rerender(widget({ main: { include_in_net_worth: false } }));
        act(() => {
            lastVisit().onSuccess();
            lastVisit().onFinish?.({ interrupted: false });
        });

        expect(refreshShownPage).toHaveBeenCalledOnce();
        expect(
            screen.getByRole('button', { name: 'Include in net worth' }),
        ).toBeInTheDocument();
    });

    it('puts the switch back when the change is not saved', () => {
        render(widget({ main: {} }));
        openManager();
        fireEvent.click(
            screen.getByRole('button', { name: 'Exclude from net worth' }),
        );
        act(() => lastVisit().onFinish?.({ interrupted: false }));

        expect(
            screen.getByRole('button', { name: 'Exclude from net worth' }),
        ).toHaveAttribute('aria-pressed', 'true');
        expect(refreshShownPage).not.toHaveBeenCalled();
    });

    it('shows what the server kept once it answers, whatever else changed meanwhile', () => {
        let interruptible: VisitOptions | null = null;
        const interrupted = new Set<VisitOptions>();
        patch.mockImplementation((_url, _data, options: VisitOptions) => {
            if (options.async) {
                return;
            }
            if (interruptible) {
                interrupted.add(interruptible);
                interruptible.onFinish?.({ interrupted: true });
            }
            interruptible = options;
        });
        render(widget({ main: {} }));
        openManager();
        fireEvent.click(
            screen.getByRole('button', { name: 'Exclude from net worth' }),
        );
        const toggle = lastVisit();
        fireEvent.click(
            screen.getByRole('button', { name: 'Hide from dashboard' }),
        );
        act(() => {
            if (!interrupted.has(toggle)) {
                toggle.onFinish?.({ interrupted: false });
            }
        });

        expect(
            screen.getByRole('button', { name: 'Exclude from net worth' }),
        ).toHaveAttribute('aria-pressed', 'true');
    });

    it('does not let the answer to a first click undo a second one', () => {
        const { rerender } = render(widget({ main: {} }));
        openManager();
        fireEvent.click(
            screen.getByRole('button', { name: 'Exclude from net worth' }),
        );
        const first = lastVisit();
        fireEvent.click(
            screen.getByRole('button', { name: 'Include in net worth' }),
        );
        rerender(widget({ main: { include_in_net_worth: false } }));
        act(() => first.onFinish?.({ interrupted: false }));

        expect(
            screen.getByRole('button', { name: 'Exclude from net worth' }),
        ).toBeInTheDocument();
    });

    it('offers no switch on a credit card', () => {
        render(widget({ main: { type: 'credit_card' } }));
        openManager();

        expect(
            screen.queryByRole('button', { name: /net worth/ }),
        ).not.toBeInTheDocument();
    });

    it('lists a mortgage folded into its property, to switch it apart', () => {
        render(
            widget({
                main: { type: 'real_estate', linked_loan_account_id: 'second' },
                second: { type: 'loan' },
            }),
        );

        expect(screen.getByTestId('card-main')).toBeInTheDocument();
        expect(screen.queryByTestId('card-second')).not.toBeInTheDocument();

        openManager();
        expect(
            screen.getAllByRole('button', { name: 'Exclude from net worth' }),
        ).toHaveLength(2);
    });
});
