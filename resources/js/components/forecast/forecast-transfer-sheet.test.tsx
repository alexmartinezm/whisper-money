import { type ProjectionInput } from '@/lib/forecast/types';
import { line } from '@/pages/forecast/forecast.fixture';
import { type ForecastData, type ForecastLine } from '@/types/forecast';
import { fireEvent, render, screen } from '@testing-library/react';
import { type ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ForecastTransferSheet } from './forecast-transfer-sheet';

// Fork-only: the sheet of a usual transfer between the user's accounts.

const saveState = vi.hoisted(() => ({
    errors: {} as Record<string, string>,
    save: vi.fn(),
}));

vi.mock('@/hooks/use-forecast-save', () => ({
    useForecastSave: () => ({
        save: saveState.save,
        processing: false,
        errors: saveState.errors,
        clearErrors: vi.fn(),
    }),
}));

vi.mock(
    '@/actions/App/Http/Controllers/Forecast/ForecastTransferController',
    () => ({
        store: () => ({ url: '/forecast/transfers', method: 'post' }),
        destroy: () => ({ url: '/forecast/transfers', method: 'delete' }),
    }),
);

vi.mock('@/hooks/use-locale', () => ({ useLocale: () => 'en' }));

// The sheet picks its side from the viewport: the desktop one here.
vi.mock('@/hooks/use-mobile', () => ({ useIsMobile: () => false }));

vi.mock('@/hooks/use-format-amount', () => ({
    useFormatAmount: () => ({
        formatAmount: (
            amount: number,
            _currencyCode: string,
            options?: { fractionDigits?: number },
        ) =>
            `€${options?.fractionDigits === undefined ? amount / 100 : (amount / 100).toFixed(options.fractionDigits)}`,
    }),
}));

const currencyCodes: string[] = [];

vi.mock('@/components/ui/amount-input', () => ({
    AmountInput: ({
        id,
        value,
        onChange,
        currencyCode,
    }: {
        id: string;
        value: number;
        onChange: (value: number) => void;
        currencyCode: string;
    }) => {
        currencyCodes.push(currencyCode);

        return (
            <input
                id={id}
                value={value}
                onChange={(event) => onChange(Number(event.target.value))}
            />
        );
    },
}));

// A native select stands in for Radix's, which does not open in jsdom.
vi.mock('@/components/ui/select', () => ({
    Select: ({
        value,
        onValueChange,
        disabled,
        children,
    }: {
        value: string;
        onValueChange: (value: string) => void;
        disabled?: boolean;
        children: ReactNode;
    }) => (
        <select
            value={value}
            disabled={disabled}
            onChange={(event) => onValueChange(event.target.value)}
        >
            {children}
        </select>
    ),
    SelectTrigger: () => null,
    SelectValue: () => null,
    SelectContent: ({ children }: { children: ReactNode }) => <>{children}</>,
    SelectItem: ({
        value,
        children,
    }: {
        value: string;
        children: ReactNode;
    }) => <option value={value}>{children}</option>,
}));

const MONTHS = ['2026-12', '2027-01', '2027-02'];
const ID = 'transfer-estimate:cash:fund';

const forecast = {
    account: { id: 'cash', name: 'Broker cash', alertThreshold: 0 },
    accounts: [
        { id: 'cash', name: 'Broker cash', currencyCode: 'EUR' },
        { id: 'fund', name: 'Index fund', currencyCode: 'EUR' },
        { id: 'other', name: 'Other fund', currencyCode: 'EUR' },
        { id: 'dollars', name: 'Dollars', currencyCode: 'USD' },
    ],
    accountChoices: [
        { id: 'cash', name: 'Broker cash' },
        { id: 'fund', name: 'Index fund' },
        { id: 'other', name: 'Other fund' },
        { id: 'dollars', name: 'Dollars' },
    ],
    currencyCode: 'EUR',
    months: [
        ...MONTHS.map((month) => ({ month, status: 'future' })),
        { month: '2027-03', status: 'locked' },
    ],
    projection: [],
    today: '2026-12-10',
} as unknown as ForecastData;

const input: ProjectionInput = {
    accounts: [
        { id: 'cash', openingBalance: 3000 },
        { id: 'fund', openingBalance: 0 },
        { id: 'other', openingBalance: 0 },
    ],
    occurrences: MONTHS.map((month) => ({
        itemId: ID,
        accountId: 'cash',
        destinationAccountId: 'fund',
        date: `${month}-18`,
        occurrenceDate: `${month}-18`,
        amount: -20000,
    })),
    estimates: [],
    startDate: '2026-12-10',
    horizonMonths: 3,
};

function transfer(overrides: Partial<ForecastLine> = {}): ForecastLine {
    return line({
        id: ID,
        name: 'Index fund',
        kind: 'transfer',
        source: 'estimate',
        anchorDate: '2027-01-18',
        direction: 'out',
        accountId: 'cash',
        amounts: Object.fromEntries(MONTHS.map((month) => [month, -20000])),
        current: {
            planned: -20000,
            real: null,
            date: '2026-12-18',
            status: 'pending',
        },
        definition: {
            id: ID,
            accountId: 'cash',
            destinationAccountId: 'fund',
            frequency: 'monthly',
            anchorDate: '2027-01-18',
            endsOn: null,
            versions: [],
            overrides: [],
        },
        transfer: {
            fromAccountId: 'cash',
            toAccountId: 'fund',
            followsIncome: false,
            adjustedMonths: [],
            stoppedMonths: [],
        },
        ...overrides,
    });
}

function renderSheet(shown: ForecastLine = transfer(), month = '2026-12') {
    render(
        <ForecastTransferSheet
            forecast={forecast}
            projectionInput={input}
            onClose={() => {}}
            line={shown}
            month={month}
        />,
    );
}

const save = () => screen.getByRole('button', { name: 'Save' });
const stop = () => screen.getByRole('switch', { name: 'Stop this transfer' });
const [fromSelect, toSelect] = [0, 1].map(
    (index) => () =>
        screen.getAllByRole('combobox')[index] as HTMLSelectElement,
);

/** The route, the body and the optimistic edit of the only save. */
function saved() {
    expect(saveState.save).toHaveBeenCalledTimes(1);

    const [route, data, edit] = saveState.save.mock.calls[0];

    return { route, data, edit };
}

describe('ForecastTransferSheet', () => {
    beforeEach(() => {
        saveState.errors = {};
        saveState.save.mockReset();
        currencyCodes.length = 0;
    });

    it('names the transfer by its two accounts and saves nothing until something changes', () => {
        renderSheet();

        expect(
            screen.getByText('Broker cash → Index fund · December 2026'),
        ).toBeInTheDocument();
        expect(screen.getByText('Before: €200')).toBeInTheDocument();
        expect(save()).toBeDisabled();
        expect(
            screen.queryByRole('button', { name: 'Back to the estimate' }),
        ).not.toBeInTheDocument();
    });

    it('shows the amount before with its cents', () => {
        renderSheet(
            transfer({
                current: {
                    planned: -12549,
                    real: null,
                    date: '2026-12-18',
                    status: 'pending',
                },
            }),
        );

        expect(screen.getByText('Before: €125.49')).toBeInTheDocument();
    });

    it("previews nothing pending when the new accounts already had this month's payment, and reloads what is left to count", () => {
        render(
            <ForecastTransferSheet
                forecast={forecast}
                projectionInput={input}
                uncountedMoves={[
                    {
                        fromAccountId: 'cash',
                        toAccountId: 'other',
                        amount: 20000,
                    },
                ]}
                onClose={() => {}}
                line={transfer()}
                month="2026-12"
            />,
        );

        fireEvent.change(toSelect(), { target: { value: 'other' } });
        fireEvent.click(save());

        expect(
            saved().edit.input.occurrences.map(
                (occurrence: { date: string }) => occurrence.date,
            ),
        ).toEqual(['2027-01-18', '2027-02-18']);
        expect(saveState.save.mock.calls[0][4]).toEqual({
            alsoReload: ['uncountedMoves'],
        });
    });

    it('stops it from the month on, under the pair its history is on', () => {
        renderSheet();

        fireEvent.click(stop());
        fireEvent.click(save());

        const { route, data, edit } = saved();

        expect(route).toEqual({ url: '/forecast/transfers', method: 'post' });
        expect(data).toEqual({
            from_account_id: 'cash',
            to_account_id: 'fund',
            month: '2026-12',
            scope: 'from_here',
            amount: 0,
            estimate: false,
            new_from_account_id: null,
            new_to_account_id: null,
        });
        // The page answers at once: nothing moves any more.
        expect(edit.input.occurrences).toEqual([]);
        expect(edit.itemIds).toEqual([ID]);
    });

    it('stops one month only', () => {
        renderSheet(transfer(), '2027-01');

        fireEvent.click(stop());
        fireEvent.click(screen.getByLabelText(/Only January 2027/));
        fireEvent.click(save());

        expect(saved().data).toMatchObject({
            month: '2027-01',
            scope: 'month',
            amount: 0,
        });
    });

    it('sets another figure', () => {
        renderSheet();

        fireEvent.change(screen.getByLabelText('Amount'), {
            target: { value: '10000' },
        });
        fireEvent.click(save());

        expect(saved().data).toMatchObject({ amount: 10000, estimate: false });
    });

    it('never reads an emptied figure as a stop: the switch is the way to stop it', () => {
        renderSheet();

        fireEvent.change(screen.getByLabelText('Amount'), {
            target: { value: '' },
        });

        expect(
            screen.getByText('To move nothing, stop the transfer.'),
        ).toBeInTheDocument();
        expect(save()).toBeDisabled();

        fireEvent.click(stop());

        expect(save()).toBeEnabled();
    });

    it("shows the figure in the transfer's own currency, whatever account the page is on", () => {
        render(
            <ForecastTransferSheet
                forecast={{
                    ...forecast,
                    currencyCode: 'USD',
                    account: { ...forecast.account, id: 'dollars' },
                }}
                projectionInput={input}
                onClose={() => {}}
                line={transfer()}
                month="2026-12"
            />,
        );

        expect(currencyCodes).toEqual(['EUR']);
        expect(
            [...toSelect().options].map((option) => option.textContent),
        ).toEqual(['Broker cash', 'Index fund', 'Other fund']);
    });

    it('moves it to another account in its currency, always from the month on', () => {
        renderSheet(transfer(), '2027-01');

        expect(
            [...toSelect().options].map((option) => option.textContent),
        ).toEqual(['Broker cash', 'Index fund', 'Other fund']);

        fireEvent.change(toSelect(), { target: { value: 'other' } });

        // No figure changes, so there are no months to choose.
        expect(
            screen.queryByText('Which months does it affect?'),
        ).not.toBeInTheDocument();
        expect(
            screen.getByText(/From January 2027 on it moves between these/),
        ).toBeInTheDocument();

        fireEvent.click(save());

        const { data, edit } = saved();

        // Only the side that changed is sent: the server keeps the other as it is in force.
        expect(data).toMatchObject({
            from_account_id: 'cash',
            to_account_id: 'fund',
            amount: null,
            new_from_account_id: null,
            new_to_account_id: 'other',
        });
        expect(
            edit.input.occurrences.map(
                (occurrence: { destinationAccountId: string }) =>
                    occurrence.destinationAccountId,
            ),
        ).toEqual(['fund', 'other', 'other']);
    });

    it('refuses the same account on both sides', () => {
        renderSheet();

        fireEvent.change(toSelect(), { target: { value: 'cash' } });

        expect(
            screen.getByText('Choose two different accounts.'),
        ).toBeInTheDocument();
        expect(save()).toBeDisabled();
    });

    it('gives a transfer that follows income no figure and no other account to leave', () => {
        renderSheet(
            transfer({
                transfer: {
                    fromAccountId: 'cash',
                    toAccountId: 'fund',
                    followsIncome: true,
                    adjustedMonths: [],
                    stoppedMonths: [],
                },
            }),
        );

        expect(screen.queryByLabelText('Amount')).not.toBeInTheDocument();
        expect(
            screen.getByText(
                /moves on a share of each income that lands in Broker cash/,
            ),
        ).toBeInTheDocument();
        expect(fromSelect()).toBeDisabled();
        expect(toSelect()).toBeEnabled();

        fireEvent.click(stop());
        fireEvent.click(save());

        expect(saved().data).toMatchObject({ amount: 0, estimate: false });
        // Its occurrences are the engine's to work out: no row is recomputed from the input.
        expect(saved().edit.itemIds).toEqual([]);
    });

    it('resumes a stopped month at what the history gives, and waits for the server to say how much', () => {
        renderSheet(
            transfer({
                amounts: { '2026-12': -20000, '2027-01': 0, '2027-02': 0 },
                transfer: {
                    fromAccountId: 'cash',
                    toAccountId: 'fund',
                    followsIncome: false,
                    adjustedMonths: ['2027-01', '2027-02'],
                    stoppedMonths: ['2027-01', '2027-02'],
                },
            }),
            '2027-01',
        );

        expect(stop()).toBeChecked();
        expect(save()).toBeDisabled();

        fireEvent.click(stop());
        fireEvent.click(save());

        const { data, edit } = saved();

        expect(data).toMatchObject({ amount: null, estimate: true });
        expect(edit).toBeNull();
    });

    it('goes back to the estimate from the month on, for a transfer the user adjusted', () => {
        renderSheet(
            transfer({
                transfer: {
                    fromAccountId: 'cash',
                    toAccountId: 'fund',
                    followsIncome: false,
                    adjustedMonths: ['2027-01', '2027-02'],
                    stoppedMonths: [],
                },
            }),
            '2027-01',
        );

        fireEvent.click(
            screen.getByRole('button', { name: 'Back to the estimate' }),
        );

        const { route, data, edit } = saved();

        expect(route).toEqual({
            url: '/forecast/transfers',
            method: 'delete',
        });
        expect(data).toEqual({
            from_account_id: 'cash',
            to_account_id: 'fund',
            month: '2027-01',
        });
        expect(edit).toBeNull();
    });

    it('keeps the pair its history is on once it moves between other accounts', () => {
        renderSheet(
            transfer({
                id: 'transfer-estimate:cash:other:cash:fund',
                definition: {
                    id: 'transfer-estimate:cash:other:cash:fund',
                    accountId: 'cash',
                    destinationAccountId: 'other',
                    frequency: 'monthly',
                    anchorDate: '2027-01-18',
                    endsOn: null,
                    versions: [],
                    overrides: [],
                },
                transfer: {
                    fromAccountId: 'cash',
                    toAccountId: 'fund',
                    followsIncome: false,
                    adjustedMonths: MONTHS,
                    stoppedMonths: [],
                },
            }),
        );

        expect(
            screen.getByText('Broker cash → Other fund · December 2026'),
        ).toBeInTheDocument();

        fireEvent.click(stop());
        fireEvent.click(save());

        expect(saved().data).toMatchObject({
            from_account_id: 'cash',
            to_account_id: 'fund',
            new_to_account_id: null,
        });
    });

    it('shows the errors of what has no field of its own', () => {
        saveState.errors = {
            month: 'This month can no longer be changed.',
            new_to_account_id: 'Choose one of the accounts in your forecast.',
        };

        renderSheet();

        expect(
            screen.getByText('This month can no longer be changed.'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('Choose one of the accounts in your forecast.'),
        ).toBeInTheDocument();
    });
});
