import { fireEvent, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import {
    type ArchivedAccount,
    ArchivedAccountsSection,
} from './archived-accounts-section';

const patch = vi.fn();

vi.mock('@inertiajs/react', () => ({
    Link: ({ children, href }: { children: ReactNode; href: string }) => (
        <a href={href}>{children}</a>
    ),
    router: { patch: (...args: unknown[]) => patch(...args) },
}));

vi.mock('@/actions/App/Http/Controllers/AccountController', () => ({
    show: { url: (id: string) => `/accounts/${id}` },
    updateArchived: { url: (id: string) => `/accounts/${id}/archived` },
}));

// The list paints every name through AccountName, the one place that knows
// how an account name is shown.
vi.mock('@/components/accounts/account-name', () => ({
    AccountName: ({ account }: { account: { name: string } }) => (
        <span data-testid="account-name">{account.name}</span>
    ),
}));

const CIPHERTEXT = 'U2FsdGVkX1+ciphertext==';

function archived(overrides: Partial<ArchivedAccount> = {}): ArchivedAccount {
    return {
        id: 'acc-1',
        name: 'Old Savings',
        name_iv: null,
        encrypted: false,
        type: 'savings',
        currency_code: 'EUR',
        archived_at: '2026-11-01T00:00:00Z',
        bank: null,
        ...overrides,
    };
}

function openSection() {
    fireEvent.click(screen.getByRole('button', { name: /archived accounts/i }));
}

describe('ArchivedAccountsSection', () => {
    beforeEach(() => {
        patch.mockClear();
    });

    it('renders nothing without archived accounts', () => {
        const { container } = render(<ArchivedAccountsSection accounts={[]} />);

        expect(container).toBeEmptyDOMElement();
    });

    it('lists each account through AccountName, linked to its page', () => {
        render(<ArchivedAccountsSection accounts={[archived()]} />);

        openSection();

        expect(screen.getByTestId('account-name')).toHaveTextContent(
            'Old Savings',
        );
        expect(
            screen.getByRole('link', { name: 'Old Savings' }),
        ).toHaveAttribute('href', '/accounts/acc-1');
    });

    it('never shows an encrypted name, whatever the server sent', () => {
        render(
            <ArchivedAccountsSection
                accounts={[
                    archived({
                        id: 'enc-1',
                        name: '',
                        name_iv: 'iv-1',
                        encrypted: true,
                    }),
                    archived({
                        id: 'enc-2',
                        name: CIPHERTEXT,
                        name_iv: 'iv-2',
                        encrypted: true,
                    }),
                ]}
            />,
        );

        openSection();

        const names = screen.getAllByTestId('account-name');
        expect(names).toHaveLength(2);
        names.forEach((name) =>
            expect(name).toHaveTextContent('Encrypted account'),
        );
        expect(screen.queryByText(CIPHERTEXT, { exact: false })).toBeNull();
        expect(
            screen.getAllByRole('button', {
                name: 'Unarchive Encrypted account',
            }),
        ).toHaveLength(2);
        expect(document.body.innerHTML).not.toContain(CIPHERTEXT);
    });

    it('brings an account back from its row', () => {
        render(<ArchivedAccountsSection accounts={[archived()]} />);

        openSection();
        fireEvent.click(
            screen.getByRole('button', { name: 'Unarchive Old Savings' }),
        );

        expect(patch).toHaveBeenCalledWith(
            '/accounts/acc-1/archived',
            { archived: false },
            expect.objectContaining({ preserveScroll: true }),
        );
    });
});
