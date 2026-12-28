import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import { withLine } from './edits';
import { followingOccurrences } from './following';
import { projectForecast } from './project';
import type { ForecastOccurrence, Projection, ProjectionInput } from './types';

interface FollowingFixture {
    name: string;
    input: ProjectionInput;
    expected: { occurrences: ForecastOccurrence[]; projection: Projection };
}

// Fork-only: both engines work the transfers that follow income out from the
// input's own income (`followingTransfers`) and mark them (`followsIncome`);
// the income's part of the band then counts, in the pessimistic minimum, only
// on the income that stays in the account.
// rust/tests/forecast_following_parity.rs reads the same fixtures, so both
// engines must agree on every figure here.
const fixtures = JSON.parse(
    readFileSync(
        resolve(process.cwd(), 'tests/Fixtures/forecast-following-parity.json'),
        'utf-8',
    ),
) as FollowingFixture[];

describe('forecast engine Rust/TS parity for transfers that follow income', () => {
    it.each(fixtures)('$name', ({ input, expected }) => {
        expect(followingOccurrences(input).occurrences).toEqual(
            expected.occurrences,
        );
        expect(projectForecast(input)).toEqual(expected.projection);
    });

    it('covers a transfer with the mark, one without it and one worked out from the income', () => {
        const marks = fixtures.map(({ input }) =>
            input.occurrences.some((occurrence) => occurrence.followsIncome),
        );

        expect(marks).toContain(true);
        expect(marks).toContain(false);
        expect(
            fixtures.some(
                ({ input }) => (input.followingTransfers ?? []).length > 0,
            ),
        ).toBe(true);
    });
});

describe('an edit of the income moves what follows it', () => {
    const input: ProjectionInput = {
        accounts: [
            { id: 'business', openingBalance: 10000 },
            { id: 'savings', openingBalance: 0 },
        ],
        occurrences: [
            {
                itemId: 'salary',
                accountId: 'business',
                destinationAccountId: null,
                date: '2027-04-15',
                occurrenceDate: '2027-04-15',
                amount: 100000,
            },
            {
                itemId: 'transfer-estimate:business:savings',
                accountId: 'business',
                destinationAccountId: 'savings',
                date: '2027-04-15',
                occurrenceDate: '2027-04-15',
                amount: -75000,
                followsIncome: true,
            },
        ],
        estimates: [],
        startDate: '2027-04-01',
        horizonMonths: 1,
        followingTransfers: [
            {
                itemId: 'transfer-estimate:business:savings',
                accountId: 'business',
                destinationAccountId: 'savings',
                sharePpm: 750000,
            },
        ],
    };
    const close = (edited: ProjectionInput, accountId: string) =>
        projectForecast(edited).accounts.find(
            (account) => account.accountId === accountId,
        )?.months[0].close;

    it('moves three quarters of the salary on while the salary is there', () => {
        expect(close(input, 'business')).toBe(35000);
        expect(close(input, 'savings')).toBe(75000);
    });

    it('moves nothing once the salary line is removed', () => {
        const edited = withLine(input, 'salary', []);

        expect(close(edited, 'business')).toBe(10000);
        expect(close(edited, 'savings')).toBe(0);
    });
});
