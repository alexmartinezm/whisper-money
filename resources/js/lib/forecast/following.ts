import {
    daysInMonth,
    formatDate,
    intdiv,
    monthKey,
    parseDate,
} from './calendar';
import type {
    FollowingTransfer,
    ForecastOccurrence,
    MonthlyEstimate,
    ProjectionInput,
} from './types';

/** Mirrors following.rs; forecast-following-parity.json keeps the two in step. */

const MILLION = 1_000_000;

interface Landed {
    lines: number;
    estimates: number;
}

export interface FollowingResult {
    occurrences: ForecastOccurrence[];
    estimated: Map<string, Map<string, number>>;
}

/** Split so that no product passes 2^53, which keeps the largest amounts exact. */
function shareOf(amount: number, sharePpm: number): number {
    return (
        intdiv(amount, MILLION) * sharePpm +
        intdiv((amount % MILLION) * sharePpm, MILLION)
    );
}

function landingDate(estimate: MonthlyEstimate, startDate: string): string {
    const first =
        estimate.month === monthKey(startDate)
            ? startDate
            : `${estimate.month}-01`;
    const [year, month, firstDay] = parseDate(first);
    const lastDay = daysInMonth(year, month);
    const day = Math.max(Math.min(estimate.day ?? lastDay, lastDay), firstDay);

    return formatDate(year, month, day);
}

function incomeByDay(
    input: ProjectionInput,
    occurrences: ForecastOccurrence[],
    sources: Iterable<string>,
): Map<string, Map<string, Landed>> {
    const income = new Map<string, Map<string, Landed>>(
        [...sources].map((accountId) => [accountId, new Map()]),
    );
    const landed = (accountId: string, date: string): Landed | null => {
        const days = income.get(accountId);

        if (!days) {
            return null;
        }

        const day = days.get(date) ?? { lines: 0, estimates: 0 };
        days.set(date, day);

        return day;
    };

    for (const occurrence of occurrences) {
        if (occurrence.destinationAccountId === null && occurrence.amount > 0) {
            const day = landed(occurrence.accountId, occurrence.date);

            if (day) {
                day.lines += occurrence.amount;
            }
        }
    }

    for (const estimate of input.estimates ?? []) {
        if (estimate.kind === 'income' && estimate.amount > 0) {
            const day = landed(
                estimate.accountId,
                landingDate(estimate, input.startDate),
            );

            if (day) {
                day.estimates += estimate.amount;
            }
        }
    }

    return income;
}

function movesIn(transfer: FollowingTransfer, month: string): boolean {
    return (
        (transfer.fromMonth == null || month >= transfer.fromMonth) &&
        (transfer.untilMonth == null || month <= transfer.untilMonth)
    );
}

function moved(
    transfers: FollowingTransfer[],
    date: string,
    landed: Landed,
    pending: boolean,
): { occurrences: ForecastOccurrence[]; estimated: number } {
    const income = landed.lines + landed.estimates;
    const occurrences: ForecastOccurrence[] = [];
    const month = monthKey(date);
    let left = income;
    let estimated = 0;

    for (const transfer of transfers) {
        if (!movesIn(transfer, month)) {
            continue;
        }

        const part = Math.min(shareOf(income, transfer.sharePpm), left);
        const amount =
            part + (pending ? Math.max(transfer.pending ?? 0, 0) : 0);
        left -= part;
        estimated += Math.min(
            shareOf(landed.estimates, transfer.sharePpm),
            part,
        );

        if (amount > 0) {
            occurrences.push({
                itemId: transfer.itemId,
                accountId: transfer.accountId,
                destinationAccountId: transfer.destinationAccountId,
                date,
                occurrenceDate: date,
                amount: -amount,
                followsIncome: true,
            });
        }
    }

    return { occurrences, estimated };
}

export function followingOccurrences(input: ProjectionInput): FollowingResult {
    const transfers = input.followingTransfers ?? [];
    const estimated = new Map<string, Map<string, number>>();

    if (transfers.length === 0) {
        return { occurrences: input.occurrences, estimated };
    }

    const bySource = new Map<string, FollowingTransfer[]>();

    for (const transfer of transfers) {
        bySource.set(transfer.accountId, [
            ...(bySource.get(transfer.accountId) ?? []),
            transfer,
        ]);
    }

    const ids = new Set(transfers.map((transfer) => transfer.itemId));
    const kept = input.occurrences.filter(
        (occurrence) =>
            !(occurrence.followsIncome && ids.has(occurrence.itemId)),
    );
    const income = incomeByDay(input, kept, bySource.keys());
    const derived: ForecastOccurrence[] = [];

    for (const [accountId, sourceTransfers] of bySource) {
        const days = income.get(accountId) ?? new Map<string, Landed>();
        const dates = [...new Set([...days.keys(), input.startDate])].sort();
        const byMonth = new Map<string, number>();

        for (const date of dates) {
            const result = moved(
                sourceTransfers,
                date,
                days.get(date) ?? { lines: 0, estimates: 0 },
                date === input.startDate,
            );
            const month = monthKey(date);

            derived.push(...result.occurrences);
            byMonth.set(month, (byMonth.get(month) ?? 0) + result.estimated);
        }

        estimated.set(accountId, byMonth);
    }

    return { occurrences: [...kept, ...derived], estimated };
}
