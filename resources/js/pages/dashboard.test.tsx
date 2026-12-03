import { type ForecastDashboardAlertData } from '@/types/forecast-entry';
import { render, screen } from '@testing-library/react';
import { type ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import Dashboard from './dashboard';

const pageProps = vi.hoisted(() => ({
    current: {} as Record<string, unknown>,
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: { visit: vi.fn() },
    usePage: () => ({
        props: {
            features: { customDashboards: false },
            ...pageProps.current,
        },
    }),
}));

vi.mock('@/layouts/app/app-sidebar-layout', () => ({
    default: ({ children }: { children: ReactNode }) => <div>{children}</div>,
}));

vi.mock('@/contexts/encryption-key-context', () => ({
    useEncryptionKey: () => ({
        isKeySet: true,
        encryptedMessageData: null,
        fetchEncryptedMessage: vi.fn(),
    }),
}));

vi.mock(
    '@/components/integration-requests/integration-requests-drawer',
    () => ({
        IntegrationRequestsDrawer: () => null,
    }),
);

vi.mock('@/components/unlock-message-dialog', () => ({
    default: () => null,
}));

vi.mock('@/components/dashboard/widgets/registry', () => ({
    SYSTEM_DASHBOARD_LAYOUT: [],
}));

// The widgets, on the classic dashboard and on the user's own ones.
vi.mock('@/components/dashboard/widgets/dashboard-layout-view', () => ({
    DashboardLayoutView: () => <div data-testid="widgets">Widgets</div>,
}));

vi.mock(
    '@/components/dashboard/custom-dashboards/custom-dashboards-view',
    () => ({
        CustomDashboardsView: ({ notice }: { notice: ReactNode }) => (
            <div data-testid="custom-dashboards">
                {notice}
                <div data-testid="widgets">Widgets</div>
            </div>
        ),
    }),
);

vi.mock('@/components/dashboard/forecast-alert-notice', () => ({
    ForecastAlertNotice: ({ alert }: { alert: ForecastDashboardAlertData }) => (
        <div data-testid="forecast-alert">Warning for {alert.month}</div>
    ),
}));

const forecastAlert: ForecastDashboardAlertData = {
    id: 'alert-1',
    accountId: 'account-1',
    accountName: 'Checking',
    currencyCode: 'EUR',
    month: '2027-04',
    lowestBalance: -15500,
    lowestOn: '2027-04-27',
    causes: [],
    remindOn: '2027-03-01',
    today: '2026-11-30',
};

/** Whether the warning comes before the widgets in the page. */
function warningBeforeWidgets(): boolean {
    const warning = screen.getByTestId('forecast-alert');
    const widgets = screen.getByTestId('widgets');

    return Boolean(
        warning.compareDocumentPosition(widgets) &
        Node.DOCUMENT_POSITION_FOLLOWING,
    );
}

describe('Dashboard', () => {
    beforeEach(() => {
        pageProps.current = {};
    });

    it.each([
        ['the classic dashboard', false],
        ["the user's own dashboards", true],
    ])(
        'opens with the forecast warning above the widgets on %s',
        (_dashboard, customDashboards) => {
            pageProps.current = {
                features: { customDashboards },
                forecastAlert,
            };
            render(<Dashboard />);

            expect(screen.getByText('Warning for 2027-04')).toBeTruthy();
            expect(warningBeforeWidgets()).toBe(true);
            // Outside the grid of widgets, not one of them.
            expect(
                screen
                    .getByTestId('widgets')
                    .contains(screen.getByTestId('forecast-alert')),
            ).toBe(false);
        },
    );

    it.each([
        ['without the Forecast flag', undefined],
        ['with no account running short', null],
    ])('shows no warning %s', (_case, alert) => {
        for (const customDashboards of [false, true]) {
            pageProps.current = {
                features: { customDashboards },
                forecastAlert: alert,
            };
            const { unmount } = render(<Dashboard />);

            expect(screen.queryByTestId('forecast-alert')).toBeNull();
            unmount();
        }
    });
});
