import { decrypt } from '@/lib/crypto';
import { getStoredKey } from '@/lib/key-storage';
import type { Account, LoanDetail, RealEstateDetail } from '@/types/account';
import { router } from '@inertiajs/react';
import {
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import { useEffect, useState } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { AccountFormData } from './account-form';
import {
    EditAccountDialog,
    type EditableAccount,
    type EditAccountTab,
} from './edit-account-dialog';

/**
 * Sync adaptation: an account whose name is still encrypted on the device.
 * The tabbed dialog starts the account part from the decrypted name, and
 * never sends it, nor shows the ciphertext, when it cannot decrypt it.
 */

const CIPHERTEXT = 'c2VjcmV0LWNpcGhlcnRleHQ=';
const IV = 'aXYtYmFzZTY0';

vi.mock('@inertiajs/react', () => ({
    router: {
        patch: vi.fn(
            (
                _url: string,
                _data: unknown,
                callbacks: { onSuccess?: () => void; onFinish?: () => void },
            ) => {
                callbacks.onSuccess?.();
                callbacks.onFinish?.();
            },
        ),
        visit: vi.fn(),
    },
    usePage: () => ({ props: { locale: 'en' } }),
}));

vi.mock('@/hooks/use-mobile', () => ({ useIsMobile: () => false }));

vi.mock('@/lib/key-storage', () => ({ getStoredKey: vi.fn() }));

vi.mock('@/lib/crypto', () => ({
    importKey: vi.fn(async () => ({})),
    decrypt: vi.fn(),
}));

vi.mock('@/actions/App/Http/Controllers/Settings/AccountController', () => ({
    update: { url: (id: string) => `/settings/accounts/${id}` },
}));

vi.mock('@/actions/App/Http/Controllers/Settings/BankController', () => ({
    store: { url: () => '/settings/banks' },
}));

vi.mock('@/actions/App/Http/Controllers/RealEstateDetailController', () => ({
    update: { url: (id: string) => `/accounts/${id}/real-estate-detail` },
}));

vi.mock('@/actions/App/Http/Controllers/LoanDetailController', () => ({
    update: { url: (id: string) => `/accounts/${id}/loan-detail` },
}));

/** The account form shows the name it starts from and lets it be typed. */
vi.mock('./account-form', () => ({
    AccountForm: ({
        initialValues,
        onChange,
    }: {
        initialValues: {
            displayName: string;
            bank: { id: string } | null;
            type: AccountFormData['type'];
            currencyCode: AccountFormData['currencyCode'];
        };
        onChange: (data: AccountFormData) => void;
    }) => {
        const [name, setName] = useState(initialValues.displayName);
        const data: AccountFormData = {
            displayName: name,
            bankId: initialValues.bank?.id ?? null,
            type: initialValues.type,
            currencyCode: initialValues.currencyCode,
            customBank: null,
            balance: null,
            investedAmount: null,
            realEstate: null,
            loan: null,
            creditLimit: null,
        };

        useEffect(() => {
            onChange(data);
            // eslint-disable-next-line react-hooks/exhaustive-deps
        }, [name]);

        return (
            <input
                data-testid="account-form"
                aria-label="Name"
                value={name}
                onChange={(event) => setName(event.target.value)}
            />
        );
    },
}));

function encrypted<T extends Account>(account: T): T {
    return { ...account, name: CIPHERTEXT, name_iv: IV, encrypted: true };
}

const checking: Account = {
    id: 'account-1',
    name: 'Checking',
    name_iv: null,
    encrypted: false,
    bank: null,
    type: 'checking',
    currency_code: 'EUR',
    banking_connection_id: null,
    external_account_id: null,
    linked_at: null,
};

const loanTerms: LoanDetail = {
    id: 'loan-detail-1',
    annual_interest_rate: '2.100',
    loan_term_months: 360,
    start_date: '2019-03-14',
    original_amount: 19600000,
    monthly_payment: 73500,
    remaining_months: 280,
};

const mortgage = {
    ...checking,
    id: 'loan-1',
    name: 'Mortgage',
    type: 'loan' as const,
    loan_detail: loanTerms,
};

const propertyDetail: RealEstateDetail = {
    id: 'detail-1',
    property_type: 'residential',
    address: 'Main St 1',
    purchase_price: 24500000,
    purchase_date: '2019-03-14',
    area_value: '86',
    area_unit: 'sqm',
    notes: null,
    revaluation_percentage: 2.5,
    linked_loan_account_id: 'loan-1',
    linked_loan_account: mortgage,
    current_market_value: null,
    current_loan_balance: null,
};

const property: EditableAccount = encrypted({
    ...checking,
    type: 'real_estate' as const,
    real_estate_detail: propertyDetail,
    loan_detail: loanTerms,
    available_loan_accounts: [mortgage],
    linked_loan_account: mortgage,
});

const loan: EditableAccount = encrypted({ ...mortgage, id: 'account-1' });

function renderDialog(account: EditableAccount, initialTab?: EditAccountTab) {
    const onOpenChange = vi.fn();

    render(
        <EditAccountDialog
            account={account}
            open={true}
            onOpenChange={onOpenChange}
            initialTab={initialTab}
        />,
    );

    return { onOpenChange };
}

function patches() {
    return vi.mocked(router.patch).mock.calls.map(([url, data]) => ({
        url,
        data: data as Record<string, unknown>,
    }));
}

/** No request names the account, and none carries the ciphertext. */
function expectNothingSentAboutTheName() {
    expect(patches().map(({ url }) => url)).not.toContain(
        '/settings/accounts/account-1',
    );
    for (const { data } of patches()) {
        expect(data).not.toHaveProperty('name');
        expect(JSON.stringify(data)).not.toContain(CIPHERTEXT);
    }
}

function expectNoCiphertextOnScreen() {
    expect(document.body.textContent).not.toContain(CIPHERTEXT);
    for (const input of document.querySelectorAll('input')) {
        expect(input.value).not.toContain(CIPHERTEXT);
        expect(input.value).not.toContain('Encrypted');
    }
}

describe('EditAccountDialog with a name encrypted on the device', () => {
    beforeEach(() => {
        vi.mocked(router.patch).mockClear();
        vi.mocked(getStoredKey).mockReset();
        vi.mocked(decrypt).mockReset();
    });

    describe('with the key on this device', () => {
        beforeEach(() => {
            vi.mocked(getStoredKey).mockReturnValue('stored-key');
            vi.mocked(decrypt).mockResolvedValue('Flat');
        });

        it('starts the account tab from the decrypted name', async () => {
            renderDialog(property);

            expect(await screen.findByLabelText('Name')).toHaveValue('Flat');
            expect(screen.getByText('Edit Flat')).toBeInTheDocument();
            expect(screen.getByText('No changes')).toBeInTheDocument();
            expectNoCiphertextOnScreen();
        });

        it('does not count decrypting the name as a change', async () => {
            const { onOpenChange } = renderDialog(property);

            await screen.findByLabelText('Name');
            fireEvent.click(screen.getByRole('button', { name: 'Save' }));

            expect(onOpenChange).toHaveBeenCalledWith(false);
            expect(router.patch).not.toHaveBeenCalled();
        });

        it('saves the name the user types, in plain text', async () => {
            const { onOpenChange } = renderDialog(property);

            fireEvent.change(await screen.findByLabelText('Name'), {
                target: { value: 'Beach flat' },
            });
            fireEvent.click(screen.getByRole('button', { name: 'Save' }));

            await waitFor(() =>
                expect(onOpenChange).toHaveBeenCalledWith(false),
            );
            expect(patches()).toEqual([
                {
                    url: '/settings/accounts/account-1',
                    data: expect.objectContaining({ name: 'Beach flat' }),
                },
            ]);
        });

        it('saves an untabbed account under the decrypted name', async () => {
            const { onOpenChange } = renderDialog(encrypted(checking));

            const name = await screen.findByLabelText('Name');
            expect(name).toHaveValue('Flat');
            fireEvent.change(name, { target: { value: 'Wallet' } });
            fireEvent.click(screen.getByRole('button', { name: 'Save' }));

            await waitFor(() =>
                expect(onOpenChange).toHaveBeenCalledWith(false),
            );
            expect(patches()[0].data).toMatchObject({ name: 'Wallet' });
        });
    });

    describe.each([
        [
            'without a key on this device',
            () => vi.mocked(getStoredKey).mockReturnValue(null),
        ],
        [
            'with a key that does not decrypt it',
            () => {
                vi.mocked(getStoredKey).mockReturnValue('other-key');
                vi.mocked(decrypt).mockRejectedValue(new Error('bad key'));
            },
        ],
    ])('%s', (_case, arrange) => {
        beforeEach(() => {
            arrange();
            vi.spyOn(console, 'error').mockImplementation(() => {});
        });

        it('shows no account form, ciphertext or placeholder', async () => {
            renderDialog(property);

            expect(
                await screen.findByText(
                    'Enter your encryption password to decrypt transactions information and accounts name.',
                ),
            ).toBeInTheDocument();
            expect(screen.queryByTestId('account-form')).toBeNull();
            expect(screen.getByText('Edit Account')).toBeInTheDocument();
            expectNoCiphertextOnScreen();
        });

        it('saves the property tab without touching the name', async () => {
            const { onOpenChange } = renderDialog(property, 'property');

            fireEvent.change(screen.getByLabelText('Address'), {
                target: { value: 'Elm St 2' },
            });
            fireEvent.click(screen.getByRole('button', { name: 'Save' }));

            await waitFor(() =>
                expect(onOpenChange).toHaveBeenCalledWith(false),
            );
            expect(patches()).toEqual([
                {
                    url: '/accounts/account-1/real-estate-detail',
                    data: expect.objectContaining({ address: 'Elm St 2' }),
                },
            ]);
            expectNothingSentAboutTheName();
        });

        it("saves a property's mortgage terms without touching the name", async () => {
            const { onOpenChange } = renderDialog(property, 'loan');

            fireEvent.change(screen.getByLabelText('Loan Term (months)'), {
                target: { value: '300' },
            });
            fireEvent.click(screen.getByRole('button', { name: 'Save' }));

            await waitFor(() =>
                expect(onOpenChange).toHaveBeenCalledWith(false),
            );
            expect(patches().map(({ url }) => url)).toEqual([
                '/accounts/loan-1/loan-detail',
            ]);
            expectNothingSentAboutTheName();
        });

        it("saves a loan's terms without touching the name", async () => {
            const { onOpenChange } = renderDialog(loan, 'loan');

            fireEvent.change(screen.getByLabelText('Loan Term (months)'), {
                target: { value: '300' },
            });
            fireEvent.click(screen.getByRole('button', { name: 'Save' }));

            await waitFor(() =>
                expect(onOpenChange).toHaveBeenCalledWith(false),
            );
            expect(patches().map(({ url }) => url)).toEqual([
                '/accounts/account-1/loan-detail',
            ]);
            expectNothingSentAboutTheName();
        });

        it('cannot save an untabbed account', async () => {
            const { onOpenChange } = renderDialog(encrypted(checking));

            await screen.findByText(
                'Enter your encryption password to decrypt transactions information and accounts name.',
            );
            const save = screen.getByRole('button', { name: 'Save' });
            expect(save).toBeDisabled();
            fireEvent.click(save);

            expect(onOpenChange).not.toHaveBeenCalled();
            expect(router.patch).not.toHaveBeenCalled();
        });
    });

    describe('while the name is being decrypted', () => {
        it('saves another tab without the name, then starts from the decrypted one', async () => {
            let finishDecrypting: (name: string) => void = () => {};
            vi.mocked(getStoredKey).mockReturnValue('stored-key');
            vi.mocked(decrypt).mockReturnValue(
                new Promise<string>((resolve) => {
                    finishDecrypting = resolve;
                }),
            );
            const { onOpenChange } = renderDialog(property, 'property');

            fireEvent.click(screen.getByRole('tab', { name: 'Account' }));
            expect(screen.queryByTestId('account-form')).toBeNull();
            expectNoCiphertextOnScreen();

            fireEvent.click(screen.getByRole('tab', { name: 'Property' }));
            fireEvent.change(screen.getByLabelText('Address'), {
                target: { value: 'Elm St 2' },
            });
            fireEvent.click(screen.getByRole('button', { name: 'Save' }));

            await waitFor(() =>
                expect(onOpenChange).toHaveBeenCalledWith(false),
            );
            expectNothingSentAboutTheName();

            finishDecrypting('Flat');
            expect(await screen.findByLabelText('Name')).toHaveValue('Flat');
            expect(
                within(
                    screen.getByRole('tab', { name: /Account/ }),
                ).queryByText('Unsaved changes'),
            ).toBeNull();
        });

        it('shows a placeholder, not an empty or encrypted name', () => {
            vi.mocked(getStoredKey).mockReturnValue('stored-key');
            vi.mocked(decrypt).mockReturnValue(new Promise<string>(() => {}));

            renderDialog(encrypted(checking));

            expect(screen.queryByTestId('account-form')).toBeNull();
            expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled();
            expectNoCiphertextOnScreen();
        });
    });

    it('names an encrypted mortgage without its ciphertext', () => {
        vi.mocked(getStoredKey).mockReturnValue(null);
        const encryptedMortgage = encrypted(mortgage);

        renderDialog(
            {
                ...property,
                available_loan_accounts: [encryptedMortgage],
                linked_loan_account: encryptedMortgage,
            },
            'loan',
        );

        expect(
            screen.getByText('Saved on the “Encrypted account” account.'),
        ).toBeInTheDocument();
        expect(document.body.textContent).not.toContain(CIPHERTEXT);
    });
});
