import type { BankingConnection } from '@/types/banking';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ConnectAccountDialog } from './connect-account-dialog';
import { ConnectAccountInline } from './connect-account-inline';

const pwa = vi.hoisted(() => ({ installed: false }));

vi.mock('@/lib/pwa', () => ({
    isInstalledPwa: () => pwa.installed,
    detectMobilePlatform: () => 'android',
}));

const { leavePage } = vi.hoisted(() => ({ leavePage: vi.fn() }));

vi.mock('@/lib/leave-page', () => ({ leavePage }));

globalThis.ResizeObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
};

const pageProps = {
    features: {},
    locale: 'es',
    openBankingEnabled: true,
    // No native integration is in beta right now: the tests of the beta
    // caveat flag Kraken themselves.
    betaProviders: [] as string[],
};

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: pageProps }),
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => (
        <a href={href}>{children}</a>
    ),
}));

const { translate } = vi.hoisted(() => ({
    translate: vi.fn((key: string) => key),
}));

vi.mock('@/utils/i18n', () => ({
    __: translate,
}));

vi.mock('@/lib/csrf', () => ({
    getCsrfToken: () => 'test-token',
}));

// Radix Select relies on pointer APIs missing in jsdom; a native select keeps
// the country step driveable without that brittleness.
vi.mock('@/components/ui/select', () => ({
    Select: ({
        children,
        onValueChange,
    }: {
        children: React.ReactNode;
        onValueChange: (value: string) => void;
    }) => (
        <select
            data-testid="country-select"
            onChange={(e) => onValueChange(e.target.value)}
        >
            {children}
        </select>
    ),
    SelectTrigger: () => null,
    SelectValue: () => null,
    SelectContent: ({ children }: { children: React.ReactNode }) => (
        <>{children}</>
    ),
    SelectItem: ({
        children,
        value,
    }: {
        children: React.ReactNode;
        value: string;
    }) => <option value={value}>{children}</option>,
}));

function liveBbvaConnection(): BankingConnection {
    return {
        id: crypto.randomUUID(),
        provider: 'enablebanking',
        aspsp_name: 'BBVA',
        aspsp_country: 'ES',
        status: 'active',
        valid_until: null,
        last_synced_at: null,
        error_message: null,
        accounts_count: 1,
        created_at: '2026-01-01T00:00:00Z',
        updated_at: '2026-01-01T00:00:00Z',
    };
}

type Institution = {
    name: string;
    country: string;
    logo: string;
    maximum_consent_validity: null;
    beta?: boolean;
};

function institution(name: string, logo = '', beta = false): Institution {
    return { name, country: 'ES', logo, maximum_consent_validity: null, beta };
}

/**
 * The dialog (settings, accounts page) and the inline flow (onboarding) run
 * the same connect flow, so one driver reaches the bank step on either.
 */
async function reachBankStep(
    connections: BankingConnection[],
    institutions: Institution[] = [
        institution('BBVA'),
        institution('CaixaBank'),
    ],
    surface: 'dialog' | 'inline' = 'dialog',
) {
    global.fetch = vi.fn().mockResolvedValue({
        ok: true,
        json: async () => institutions,
    }) as unknown as typeof fetch;

    render(
        surface === 'dialog' ? (
            <ConnectAccountDialog
                open
                onOpenChange={vi.fn()}
                connections={connections}
            />
        ) : (
            <ConnectAccountInline onBack={vi.fn()} connections={connections} />
        ),
    );

    fireEvent.change(screen.getByTestId('country-select'), {
        target: { value: 'ES' },
    });
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

    // The search box is what the bank step is; its placeholder names whatever
    // the dialog is offering, which is not the same with open banking off.
    await waitFor(() =>
        expect(
            screen.getByPlaceholderText(
                pageProps.openBankingEnabled
                    ? 'Search banks...'
                    : 'Search providers...',
            ),
        ).toBeInTheDocument(),
    );
}

beforeEach(() => {
    vi.clearAllMocks();
    pageProps.openBankingEnabled = true;
    pageProps.betaProviders = [];
    pwa.installed = false;
});

describe('ConnectAccountDialog', () => {
    it('names the countries in the active locale', () => {
        render(<ConnectAccountDialog open onOpenChange={vi.fn()} />);

        expect(
            screen.getByRole('option', { name: 'España' }),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('option', { name: 'Spain' }),
        ).not.toBeInTheDocument();
    });

    it('shows Interactive Brokers as a connectable provider', async () => {
        await reachBankStep([]);

        expect(
            screen.getByRole('button', { name: /Interactive Brokers/ }),
        ).toBeInTheDocument();
    });

    it('keeps an already-connected bank selectable and badges it', async () => {
        await reachBankStep([liveBbvaConnection()]);

        const bbva = screen.getByRole('button', { name: /BBVA/ });
        expect(bbva).not.toHaveAttribute('aria-disabled', 'true');
        expect(screen.getByText('Already connected')).toBeInTheDocument();

        // A bank without a live connection shows no badge.
        const caixa = screen.getByRole('button', { name: /CaixaBank/ });
        expect(caixa).not.toHaveTextContent('Already connected');
    });

    it('gates Connect behind the replace acknowledgement', async () => {
        await reachBankStep([liveBbvaConnection()]);

        fireEvent.click(screen.getByRole('button', { name: /BBVA/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

        expect(
            screen.getByText('This may replace your existing connection'),
        ).toBeInTheDocument();

        const connect = screen.getByRole('button', { name: 'Connect' });
        expect(connect).toBeDisabled();

        fireEvent.click(screen.getByRole('checkbox'));
        expect(connect).toBeEnabled();
    });

    it('points another account from the same login to the existing connection', async () => {
        const existing = liveBbvaConnection();
        await reachBankStep([existing]);

        fireEvent.click(screen.getByRole('button', { name: /BBVA/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

        expect(
            screen.getByText(/To add another account from that login, use/),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Synced accounts' }),
        ).toHaveAttribute(
            'href',
            expect.stringContaining(`/connections/${existing.id}/accounts`),
        );
        expect(
            screen.getByText(
                "Only continue if you are signing in with a different login, like a partner's.",
            ),
        ).toBeInTheDocument();
    });

    it('translates the word between the support links', async () => {
        await reachBankStep([liveBbvaConnection()]);

        fireEvent.click(screen.getByRole('button', { name: /BBVA/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

        expect(translate).toHaveBeenCalledWith('or');
    });

    it('links to the existing connection from the onboarding flow too', async () => {
        const existing = liveBbvaConnection();
        await reachBankStep([existing], [institution('BBVA')], 'inline');

        fireEvent.click(screen.getByRole('button', { name: /BBVA/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

        expect(
            screen.getByRole('link', { name: 'Synced accounts' }),
        ).toHaveAttribute(
            'href',
            expect.stringContaining(`/connections/${existing.id}/accounts`),
        );
    });

    it('names Synced accounts without a link while the connection awaits mapping', async () => {
        await reachBankStep([
            { ...liveBbvaConnection(), status: 'awaiting_mapping' },
        ]);

        fireEvent.click(screen.getByRole('button', { name: /BBVA/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

        expect(
            screen.getByText(/To add another account from that login, use/),
        ).toHaveTextContent('Synced accounts');
        expect(
            screen.queryByRole('link', { name: 'Synced accounts' }),
        ).not.toBeInTheDocument();
    });

    it('requires every provider credential before connecting', async () => {
        await reachBankStep([]);

        fireEvent.click(screen.getByRole('button', { name: /Binance/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

        const connect = screen.getByRole('button', { name: 'Connect' });
        expect(connect).toBeDisabled();

        fireEvent.change(screen.getByLabelText('API Key'), {
            target: { value: 'key' },
        });
        expect(connect).toBeDisabled();

        fireEvent.change(screen.getByLabelText('API Secret'), {
            target: { value: 'secret' },
        });
        expect(connect).toBeEnabled();
    });

    it('does not warn when connecting a fresh bank', async () => {
        await reachBankStep([liveBbvaConnection()]);

        fireEvent.click(screen.getByRole('button', { name: /CaixaBank/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

        expect(
            screen.queryByText('This may replace your existing connection'),
        ).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Connect' })).toBeEnabled();
    });

    it('shows Wise once, preferring the native integration over the aggregator', async () => {
        await reachBankStep(
            [],
            [institution('Abanca'), institution('Wise', 'aggregator-logo')],
        );

        expect(screen.getAllByText('Wise')).toHaveLength(1);
        // The surviving entry is the native provider, with its own logo —
        // not the aggregator's.
        const wiseButton = screen.getByRole('button', { name: 'Wise' });
        expect(wiseButton.querySelector('img')).toHaveAttribute(
            'src',
            '/images/banks/logos/wise.png',
        );
    });

    it('does not duplicate banks when the search is filtered repeatedly', async () => {
        await reachBankStep(
            [],
            [institution('Abanca'), institution('Wise', 'aggregator-logo')],
        );
        const search = screen.getByPlaceholderText('Search banks...');

        for (const query of ['wise', '', 'wise', '']) {
            fireEvent.change(search, { target: { value: query } });
        }

        expect(screen.getAllByText('Wise')).toHaveLength(1);
    });

    it('badges the banks the picker marks as beta', async () => {
        await reachBankStep(
            [],
            [institution('Openbank', '', true), institution('BBVA')],
        );

        expect(
            screen.getByRole('button', { name: /Openbank/ }),
        ).toHaveTextContent('Beta');
        expect(
            screen.getByRole('button', { name: /^BBVA/ }),
        ).not.toHaveTextContent('Beta');
    });

    it('spells the beta caveat out on the confirm step', async () => {
        await reachBankStep(
            [],
            [institution('Openbank', '', true), institution('BBVA')],
        );

        fireEvent.click(screen.getByRole('button', { name: /Openbank/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

        expect(
            screen.getByText('This bank is still in beta'),
        ).toBeInTheDocument();
        // Still connectable: beta informs, it does not gate.
        expect(screen.getByRole('button', { name: 'Connect' })).toBeEnabled();
    });

    // The beta list is the server's (`banking.beta_banks`, shared as
    // `betaProviders`), the same one the connections page badges from.
    it('flags a native integration in beta with its own caveat', async () => {
        pageProps.betaProviders = ['kraken'];
        await reachBankStep([], [institution('BBVA')]);

        const kraken = screen.getByRole('button', { name: /Kraken/ });
        expect(kraken).toHaveTextContent('Beta');

        fireEvent.click(kraken);
        fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

        expect(screen.getByText('New integration in beta')).toBeInTheDocument();
        expect(
            screen.queryByText('This bank is still in beta'),
        ).not.toBeInTheDocument();
        expect(
            screen.getByText('Account → Connections & APIs'),
        ).toBeInTheDocument();
    });

    it('drops the beta badge once the provider leaves the beta list', async () => {
        await reachBankStep([], [institution('BBVA')]);

        expect(
            screen.getByRole('button', { name: /Kraken/ }),
        ).not.toHaveTextContent('Beta');
    });

    // With no open-banking credentials the catalogue comes back empty, so the
    // dialog offers only the API-key providers — and stops calling them banks.
    it('offers the providers and drops the bank wording when open banking is off', async () => {
        pageProps.openBankingEnabled = false;

        await reachBankStep([], []);

        expect(
            screen.getByPlaceholderText('Search providers...'),
        ).toBeInTheDocument();
        expect(screen.getByText('Select a provider.')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: /Coinbase/ }),
        ).toBeInTheDocument();
    });

    it('says nothing about beta for a stable connector', async () => {
        await reachBankStep(
            [],
            [institution('Openbank', '', true), institution('BBVA')],
        );

        fireEvent.click(screen.getByRole('button', { name: /^BBVA/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

        expect(
            screen.queryByText('This bank is still in beta'),
        ).not.toBeInTheDocument();
    });
});

describe('ConnectAccountInline', () => {
    // Onboarding's confirm step has to tell a new native integration from a
    // bank that fails more often, as the dialog does.
    it('flags a native integration in beta with its own caveat', async () => {
        pageProps.betaProviders = ['kraken'];
        await reachBankStep([], [institution('BBVA')], 'inline');

        const kraken = screen.getByRole('button', { name: /Kraken/ });
        expect(kraken).toHaveTextContent('Beta');

        fireEvent.click(kraken);
        fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

        expect(screen.getByText('New integration in beta')).toBeInTheDocument();
        expect(
            screen.queryByText('This bank is still in beta'),
        ).not.toBeInTheDocument();
    });
});

// The dialog (settings, accounts page) and the inline flow (onboarding) share
// the connect flow, and both warn before a bank redirect in the installed app.
describe.each(['dialog', 'inline'] as const)(
    'the %s in the installed app',
    (surface) => {
        it('suggests the browser before the bank redirect, without blocking it', async () => {
            pwa.installed = true;
            await reachBankStep([], [institution('BBVA')], surface);
            global.fetch = vi.fn().mockResolvedValue({
                ok: true,
                json: async () => ({ redirect_url: 'https://bank.test/auth' }),
            }) as unknown as typeof fetch;

            fireEvent.click(screen.getByRole('button', { name: /BBVA/ }));
            fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

            expect(
                screen.getByText('Better from the browser'),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('button', { name: /Open in browser/ }),
            ).toBeInTheDocument();

            fireEvent.click(
                screen.getByRole('button', { name: 'Connect here anyway' }),
            );

            await waitFor(() =>
                expect(leavePage).toHaveBeenCalledWith(
                    'https://bank.test/auth',
                ),
            );
        });

        it('stays out of a browser tab', async () => {
            await reachBankStep([], [institution('BBVA')], surface);

            fireEvent.click(screen.getByRole('button', { name: /BBVA/ }));
            fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

            expect(
                screen.queryByText('Better from the browser'),
            ).not.toBeInTheDocument();
            expect(
                screen.getByRole('button', { name: 'Connect' }),
            ).toBeInTheDocument();
        });

        // An API-key provider connects in place, with no bank redirect to lose.
        it('says nothing for an API-key provider', async () => {
            pwa.installed = true;
            await reachBankStep([], [institution('BBVA')], surface);

            fireEvent.click(screen.getByRole('button', { name: /Kraken/ }));
            fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

            expect(
                screen.queryByText('Better from the browser'),
            ).not.toBeInTheDocument();
            expect(
                screen.getByRole('button', { name: 'Connect' }),
            ).toBeInTheDocument();
        });
    },
);
