import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import {
    PwaBankRedirectNotice,
    usePwaReconnectGate,
} from './pwa-bank-redirect-notice';

const mocks = vi.hoisted(() => ({
    installed: false,
    platform: 'android' as 'android' | 'ios' | null,
    leavePage: vi.fn(),
    toast: { success: vi.fn(), error: vi.fn() },
}));

vi.mock('@/lib/pwa', () => ({
    isInstalledPwa: () => mocks.installed,
    detectMobilePlatform: () => mocks.platform,
}));
vi.mock('@/lib/leave-page', () => ({ leavePage: mocks.leavePage }));
vi.mock('sonner', () => ({ toast: mocks.toast }));
vi.mock('@/utils/i18n', () => ({
    __: (key: string, replacements?: Record<string, string>) =>
        Object.entries(replacements ?? {}).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

const reconnectPath = '/open-banking/connections/c-1/reconnect';

describe('PwaBankRedirectNotice', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        mocks.platform = 'android';
    });

    it('opens the page in Chrome on Android', () => {
        render(<PwaBankRedirectNotice browserUrl={reconnectPath} />);

        fireEvent.click(
            screen.getByRole('button', { name: /Open in browser/ }),
        );

        const host = window.location.host;
        expect(mocks.leavePage).toHaveBeenCalledWith(
            expect.stringMatching(
                new RegExp(
                    `^intent://${host}${reconnectPath}#Intent;scheme=https;package=com\\.android\\.chrome;`,
                ),
            ),
        );
    });

    it('copies the link for Safari on iOS', async () => {
        mocks.platform = 'ios';
        const writeText = vi.fn().mockResolvedValue(undefined);
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        });

        render(<PwaBankRedirectNotice browserUrl={reconnectPath} />);
        fireEvent.click(screen.getByRole('button', { name: /Copy link/ }));

        await waitFor(() =>
            expect(mocks.toast.success).toHaveBeenCalledWith(
                'Link copied. Paste it in Safari.',
            ),
        );
        expect(writeText).toHaveBeenCalledWith(
            `${window.location.origin}${reconnectPath}`,
        );
        expect(mocks.leavePage).not.toHaveBeenCalled();
    });
});

function GateHarness({
    proceed,
    beta,
}: {
    proceed: () => void;
    beta?: boolean;
}) {
    const { requestReconnect, reconnectDialog } = usePwaReconnectGate();

    return (
        <>
            <button
                onClick={() =>
                    requestReconnect({
                        bankName: 'BBVA',
                        browserUrl: reconnectPath,
                        beta,
                        reconnectHere: proceed,
                    })
                }
            >
                Reconnect
            </button>
            {reconnectDialog}
        </>
    );
}

describe('usePwaReconnectGate', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        mocks.installed = false;
        mocks.platform = 'android';
    });

    it('leaves a desktop install alone, where the round trip stays in one window', () => {
        mocks.installed = true;
        mocks.platform = null;
        const proceed = vi.fn();
        render(<GateHarness proceed={proceed} />);

        fireEvent.click(screen.getByRole('button', { name: 'Reconnect' }));

        expect(proceed).toHaveBeenCalledOnce();
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });

    it('goes straight to the bank in a browser tab', () => {
        const proceed = vi.fn();
        render(<GateHarness proceed={proceed} />);

        fireEvent.click(screen.getByRole('button', { name: 'Reconnect' }));

        expect(proceed).toHaveBeenCalledOnce();
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });

    it('asks first in the installed app', () => {
        mocks.installed = true;
        const proceed = vi.fn();
        render(<GateHarness proceed={proceed} />);

        fireEvent.click(screen.getByRole('button', { name: 'Reconnect' }));
        expect(screen.getByRole('dialog')).toBeInTheDocument();
        expect(proceed).not.toHaveBeenCalled();
        expect(screen.getByText('Reconnect BBVA')).toBeInTheDocument();
        expect(screen.getByText('Better from the browser')).toBeInTheDocument();

        fireEvent.click(
            screen.getByRole('button', { name: 'Reconnect here anyway' }),
        );

        expect(proceed).toHaveBeenCalledOnce();
    });

    // The bank's beta flag comes from `banking.beta_banks`, as on its badge.
    it('repeats the beta caveat for a bank on the beta list', () => {
        mocks.installed = true;
        render(<GateHarness proceed={vi.fn()} beta />);

        fireEvent.click(screen.getByRole('button', { name: 'Reconnect' }));

        expect(
            screen.getByText('This bank is still in beta'),
        ).toBeInTheDocument();
    });

    it('leaves the beta caveat out for any other bank', () => {
        mocks.installed = true;
        render(<GateHarness proceed={vi.fn()} />);

        fireEvent.click(screen.getByRole('button', { name: 'Reconnect' }));

        expect(
            screen.queryByText('This bank is still in beta'),
        ).not.toBeInTheDocument();
    });

    it('does nothing when the user cancels', () => {
        mocks.installed = true;
        const proceed = vi.fn();
        render(<GateHarness proceed={proceed} />);

        fireEvent.click(screen.getByRole('button', { name: 'Reconnect' }));
        expect(screen.getByRole('dialog')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));

        expect(proceed).not.toHaveBeenCalled();
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });
});
