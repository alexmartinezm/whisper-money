import { line } from '@/pages/forecast/forecast.fixture';
import { type ForecastLine } from '@/types/forecast';
import { describe, expect, it } from 'vitest';
import { projectForecast } from './project';
import {
    type TransferEdit,
    transferDetails,
    transferTarget,
    withTransferEdit,
} from './transfer-edits';
import type { ForecastOccurrence, ProjectionInput } from './types';

// Fork-only: what the sheet of a usual transfer does to the projection
// input before the server answers
// (see rust/src/services/forecast/transfer_adjustments.rs).

const MONTHS = ['2026-12', '2027-01', '2027-02'];
const CONTRIBUTION = 'transfer-estimate:cash:fund';
const SWEEP = 'transfer-estimate:business:savings';

function contribution(overrides: Partial<ForecastLine> = {}): ForecastLine {
    return line({
        id: CONTRIBUTION,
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
            id: CONTRIBUTION,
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

function moving(month: string, amount = 20000): ForecastOccurrence {
    return {
        itemId: CONTRIBUTION,
        accountId: 'cash',
        destinationAccountId: 'fund',
        date: `${month}-18`,
        occurrenceDate: `${month}-18`,
        amount: -amount,
    };
}

const input: ProjectionInput = {
    accounts: [
        { id: 'cash', openingBalance: 3000 },
        { id: 'fund', openingBalance: 0 },
        { id: 'other', openingBalance: 0 },
    ],
    occurrences: MONTHS.map((month) => moving(month)),
    estimates: [],
    startDate: '2026-12-10',
    horizonMonths: 3,
};

const edit = (overrides: Partial<TransferEdit>): TransferEdit => ({
    month: '2026-12',
    scope: 'from_here',
    amount: null,
    accounts: null,
    ...overrides,
});

/** What the edited input moves, as "date from>to amount". */
function moves(edited: ProjectionInput): string[] {
    return edited.occurrences
        .map(
            (occurrence) =>
                `${occurrence.date} ${occurrence.accountId}>${occurrence.destinationAccountId} ${-occurrence.amount}`,
        )
        .sort();
}

const closes = (edited: ProjectionInput, accountId: string) =>
    projectForecast(edited)
        .accounts.find((account) => account.accountId === accountId)
        ?.months.map((month) => month.close);

describe('a usual transfer with a day and a figure of its own', () => {
    it('moves nothing from the month the user stops it in', () => {
        const edited = withTransferEdit(
            input,
            contribution(),
            edit({ month: '2027-01', amount: 0 }),
            MONTHS,
        );

        expect(moves(edited)).toEqual(['2026-12-18 cash>fund 20000']);
        expect(closes(edited, 'cash')).toEqual([-17000, -17000, -17000]);
    });

    it('stops one month only', () => {
        const edited = withTransferEdit(
            input,
            contribution(),
            edit({ month: '2027-01', scope: 'month', amount: 0 }),
            MONTHS,
        );

        expect(moves(edited)).toEqual([
            '2026-12-18 cash>fund 20000',
            '2027-02-18 cash>fund 20000',
        ]);
    });

    it('leaves to move, in the month in progress, what the figure has left after what already went', () => {
        const edited = withTransferEdit(
            input,
            contribution({
                current: {
                    planned: -20000,
                    real: -6000,
                    date: '2026-12-18',
                    status: 'pending',
                },
            }),
            edit({ amount: 10000 }),
            MONTHS,
        );

        expect(moves(edited)).toEqual([
            '2026-12-18 cash>fund 4000',
            '2027-01-18 cash>fund 10000',
            '2027-02-18 cash>fund 10000',
        ]);
    });

    it('puts a figure in a month that had nothing to move, on its usual day', () => {
        const stopped = {
            ...input,
            occurrences: [moving('2026-12'), moving('2027-02')],
        };
        const edited = withTransferEdit(
            stopped,
            contribution(),
            edit({ month: '2027-01', scope: 'month', amount: 5000 }),
            MONTHS,
        );

        expect(moves(edited)).toEqual([
            '2026-12-18 cash>fund 20000',
            '2027-01-18 cash>fund 5000',
            '2027-02-18 cash>fund 20000',
        ]);
    });

    it('moves it to other accounts from a month on, the earlier months left where they were', () => {
        const edited = withTransferEdit(
            input,
            contribution(),
            edit({
                month: '2027-01',
                accounts: { from: 'cash', to: 'other' },
            }),
            MONTHS,
        );

        expect(moves(edited)).toEqual([
            '2026-12-18 cash>fund 20000',
            '2027-01-18 cash>other 20000',
            '2027-02-18 cash>other 20000',
        ]);
        expect(closes(edited, 'fund')).toEqual([20000, 20000, 20000]);
        expect(closes(edited, 'other')).toEqual([0, 20000, 40000]);
        // The account it leaves is no worse off.
        expect(closes(edited, 'cash')).toEqual(closes(input, 'cash'));
    });

    describe('what already went this month between the accounts it is moved to', () => {
        const toOther = edit({ accounts: { from: 'cash', to: 'other' } });
        const paid = (to: string, amount: number) => [
            { fromAccountId: 'cash', toAccountId: to, amount },
        ];
        /** What December still moves after the edit. */
        const leftInDecember = (
            line: ForecastLine,
            change: TransferEdit,
            uncounted: ReturnType<typeof paid>,
            before = input,
        ) =>
            moves(
                withTransferEdit(before, line, change, MONTHS, uncounted),
            ).filter((move) => move.startsWith('2026-12'));
        const settled = {
            ...input,
            occurrences: [moving('2027-01'), moving('2027-02')],
        };
        const movedToOther = (countedAfterMove: number, real: number | null) =>
            contribution({
                current: {
                    planned: -20000,
                    real,
                    date: '2026-12-18',
                    status: 'pending',
                },
                definition: {
                    ...contribution().definition,
                    destinationAccountId: 'other',
                },
                transfer: {
                    fromAccountId: 'cash',
                    toAccountId: 'fund',
                    followsIncome: false,
                    adjustedMonths: MONTHS,
                    stoppedMonths: [],
                    countedAfterMove,
                },
            });

        it('leaves nothing pending when it covers the month, as the server does', () => {
            const edited = withTransferEdit(
                input,
                contribution(),
                toOther,
                MONTHS,
                paid('other', 20000),
            );

            expect(moves(edited)).toEqual([
                '2027-01-18 cash>other 20000',
                '2027-02-18 cash>other 20000',
            ]);
            expect(closes(edited, 'cash')).toEqual([3000, -17000, -37000]);
        });

        it('leaves the rest when it falls short, against the figure of the same edit', () => {
            expect(
                leftInDecember(
                    contribution(),
                    { ...toOther, amount: 40000 },
                    paid('other', 30000),
                ),
            ).toEqual(['2026-12-18 cash>other 10000']);
        });

        it('counts only what went to those accounts, and only from the month in progress', () => {
            expect(
                leftInDecember(contribution(), toOther, paid('savings', 20000)),
            ).toEqual(['2026-12-18 cash>other 20000']);
            expect(
                leftInDecember(
                    contribution(),
                    { ...toOther, month: '2027-01' },
                    paid('other', 20000),
                ),
            ).toEqual(['2026-12-18 cash>fund 20000']);
        });

        it('stops counting it once the transfer goes elsewhere or back', () => {
            for (const to of ['savings', 'fund']) {
                expect(
                    leftInDecember(
                        movedToOther(20000, -20000),
                        edit({ accounts: { from: 'cash', to } }),
                        [],
                        settled,
                    ),
                ).toEqual([`2026-12-18 cash>${to} 20000`]);
            }
        });

        it('counts more of the same payment when the figure is raised', () => {
            expect(
                leftInDecember(
                    movedToOther(20000, -20000),
                    edit({ amount: 40000 }),
                    paid('other', 10000),
                    settled,
                ),
            ).toEqual(['2026-12-18 cash>other 10000']);
        });
    });

    it('leaves every other line of the input alone', () => {
        const rent: ForecastOccurrence = {
            itemId: 'rent',
            accountId: 'cash',
            destinationAccountId: null,
            date: '2027-01-05',
            occurrenceDate: '2027-01-05',
            amount: -100,
        };
        const edited = withTransferEdit(
            { ...input, occurrences: [...input.occurrences, rent] },
            contribution(),
            edit({ amount: 0 }),
            MONTHS,
        );

        expect(edited.occurrences).toEqual([rent]);
    });
});

describe('a usual transfer that follows income', () => {
    const sweep = line({
        id: SWEEP,
        kind: 'transfer',
        source: 'estimate',
        accountId: 'business',
        definition: {
            id: SWEEP,
            accountId: 'business',
            destinationAccountId: 'savings',
            frequency: 'monthly',
            anchorDate: '2027-01-28',
            endsOn: null,
            versions: [],
            overrides: [],
        },
        transfer: {
            fromAccountId: 'business',
            toAccountId: 'savings',
            followsIncome: true,
            adjustedMonths: [],
            stoppedMonths: [],
        },
    });
    const following: ProjectionInput = {
        accounts: [
            { id: 'business', openingBalance: 10000 },
            { id: 'savings', openingBalance: 0 },
            { id: 'fund', openingBalance: 0 },
        ],
        // As the server sends them: already worked out, and marked.
        occurrences: MONTHS.map((month) => ({
            itemId: SWEEP,
            accountId: 'business',
            destinationAccountId: 'savings',
            date: `${month}-28`,
            occurrenceDate: `${month}-28`,
            amount: -300000,
            followsIncome: true,
        })),
        estimates: MONTHS.map((month) => ({
            accountId: 'business',
            month,
            amount: 300000,
            kind: 'income' as const,
            day: 28,
        })),
        startDate: '2026-12-10',
        horizonMonths: 3,
        followingTransfers: [
            {
                itemId: SWEEP,
                accountId: 'business',
                destinationAccountId: 'savings',
                sharePpm: 1_000_000,
                pending: 0,
            },
        ],
    };

    it('leaves the income of a stopped month in its account, and sweeps it nowhere', () => {
        const edited = withTransferEdit(
            following,
            sweep,
            edit({ month: '2027-01', scope: 'month', amount: 0 }),
            MONTHS,
        );

        expect(
            edited.followingTransfers?.map((transfer) => [
                transfer.fromMonth,
                transfer.untilMonth,
            ]),
        ).toEqual([
            [null, '2026-12'],
            ['2027-02', null],
        ]);
        // The engine works the occurrences out again: none is left over from before.
        expect(edited.occurrences).toEqual([]);
        expect(closes(edited, 'business')).toEqual([10000, 310000, 310000]);
        expect(closes(edited, 'savings')).toEqual([300000, 300000, 600000]);
        expect(closes(edited, 'fund')).toEqual([0, 0, 0]);
    });

    it('has no definition left once it is stopped from the first month on', () => {
        const edited = withTransferEdit(
            following,
            sweep,
            edit({ amount: 0 }),
            MONTHS,
        );

        expect(edited.followingTransfers).toEqual([]);
        expect(closes(edited, 'business')).toEqual([310000, 610000, 910000]);
        expect(closes(edited, 'savings')).toEqual([0, 0, 0]);
    });

    it('sends the same share somewhere else from a month on', () => {
        const edited = withTransferEdit(
            following,
            sweep,
            edit({
                month: '2027-02',
                accounts: { from: 'business', to: 'fund' },
            }),
            MONTHS,
        );

        expect(
            edited.followingTransfers?.map((transfer) => [
                transfer.destinationAccountId,
                transfer.sharePpm,
                transfer.fromMonth,
                transfer.untilMonth,
            ]),
        ).toEqual([
            ['savings', 1_000_000, null, '2027-01'],
            ['fund', 1_000_000, '2027-02', null],
        ]);
        expect(closes(edited, 'business')).toEqual(
            closes(following, 'business'),
        );
        expect(closes(edited, 'savings')).toEqual([300000, 600000, 600000]);
        expect(closes(edited, 'fund')).toEqual([0, 0, 300000]);
    });

    it('stops one month of a transfer it also sends somewhere else', () => {
        const edited = withTransferEdit(
            following,
            sweep,
            edit({
                month: '2027-01',
                scope: 'month',
                amount: 0,
                accounts: { from: 'business', to: 'fund' },
            }),
            MONTHS,
        );

        expect(closes(edited, 'savings')).toEqual([300000, 300000, 300000]);
        expect(closes(edited, 'fund')).toEqual([0, 0, 300000]);
        expect(closes(edited, 'business')).toEqual([10000, 310000, 310000]);
    });
});

describe('what a cell of a usual transfer opens', () => {
    it('opens its sheet in a month it has a figure in, a stopped one included', () => {
        const stopped = contribution({
            amounts: { '2026-12': -20000, '2027-01': 0 },
        });

        expect(transferTarget(stopped, '2027-01')).toEqual({
            kind: 'transfer',
            line: stopped,
            month: '2027-01',
        });
        expect(transferTarget(stopped, '2027-02')).toBeNull();
    });

    it('reads the pair of one the server says nothing more about from its row', () => {
        const untouched = contribution({ transfer: undefined });

        expect(transferTarget(untouched, '2026-12')?.kind).toBe('transfer');
        expect(transferDetails(untouched)).toEqual({
            fromAccountId: 'cash',
            toAccountId: 'fund',
            followsIncome: false,
            adjustedMonths: [],
            stoppedMonths: [],
        });
    });

    it('opens nothing for a line that is not a usual transfer', () => {
        expect(
            transferTarget(line({ amounts: { '2026-12': -1 } }), '2026-12'),
        ).toBeNull();
    });
});
