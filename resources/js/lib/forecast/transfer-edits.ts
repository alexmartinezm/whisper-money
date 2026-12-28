import { monthKey, monthStart, onDay } from '@/lib/forecast/calendar';
import { type EstimateScope } from '@/lib/forecast/edits';
import {
    type FollowingTransfer,
    type ForecastOccurrence,
    type ProjectionInput,
} from '@/lib/forecast/types';
import {
    type ForecastLine,
    type ForecastTransferEstimate,
    type ForecastUncountedMove,
} from '@/types/forecast';

/**
 * What the sheet of a usual transfer between the user's accounts does to
 * the projection input, applied on the client so the sheet can say what the
 * change does to the lowest balance and the page answers at once (fork-only).
 * It mirrors rust/src/services/forecast/transfer_adjustments.rs for the edit
 * the sheet makes; the server's answer replaces it when it lands.
 */

export function transferTarget(
    line: ForecastLine,
    month: string,
): { kind: 'transfer'; line: ForecastLine; month: string } | null {
    return line.source === 'estimate' && line.amounts[month] !== undefined
        ? { kind: 'transfer', line, month }
        : null;
}

/**
 * The pair a usual transfer's adjustments are kept under and the months it is
 * adjusted in. The server only sends them for one that follows income or that
 * the user adjusted: any other is on the two accounts of its row.
 */
export function transferDetails(line: ForecastLine): ForecastTransferEstimate {
    return (
        line.transfer ?? {
            fromAccountId: line.definition.accountId,
            toAccountId: line.definition.destinationAccountId ?? '',
            followsIncome: false,
            adjustedMonths: [],
            stoppedMonths: [],
        }
    );
}

export interface TransferEdit {
    month: string;
    /** The months the figure covers; the accounts always change from the month on. */
    scope: EstimateScope;
    /** The month's figure, positive; zero stops the transfer, null leaves it as it is. */
    amount: number | null;
    accounts: { from: string; to: string } | null;
}

const previousMonth = (month: string) =>
    monthKey(monthStart(`${month}-01`, -1));

const nextMonth = (month: string) => monthKey(monthStart(`${month}-01`, 1));

function setsFigureIn(edit: TransferEdit, month: string): boolean {
    return edit.scope === 'month' ? month === edit.month : month >= edit.month;
}

function clipped(
    transfer: FollowingTransfer,
    from: string | null,
    until: string | null,
): FollowingTransfer | null {
    const fromMonth =
        from !== null && (transfer.fromMonth ?? '') < from
            ? from
            : (transfer.fromMonth ?? null);
    const untilMonth =
        until !== null && (transfer.untilMonth ?? '9999-99') > until
            ? until
            : (transfer.untilMonth ?? null);

    if (fromMonth !== null && untilMonth !== null && fromMonth > untilMonth) {
        return null;
    }

    return { ...transfer, fromMonth, untilMonth };
}

function without(
    transfer: FollowingTransfer,
    from: string,
    until: string | null,
): FollowingTransfer[] {
    return [
        clipped(transfer, null, previousMonth(from)),
        until === null ? null : clipped(transfer, nextMonth(until), null),
    ].filter((part): part is FollowingTransfer => part !== null);
}

function editedFollowing(
    transfers: FollowingTransfer[],
    itemId: string,
    edit: TransferEdit,
    firstMonth: string,
): FollowingTransfer[] {
    const moved = edit.accounts;
    const stoppedUntil = edit.scope === 'month' ? edit.month : null;

    return transfers.flatMap((transfer) => {
        if (transfer.itemId !== itemId) {
            return [transfer];
        }

        const rerouted =
            moved === null
                ? [transfer]
                : [
                      clipped(transfer, null, previousMonth(edit.month)),
                      clipped(
                          { ...transfer, destinationAccountId: moved.to },
                          edit.month,
                          null,
                      ),
                  ].filter((part): part is FollowingTransfer => part !== null);
        const parts =
            edit.amount === 0
                ? rerouted.flatMap((part) =>
                      without(part, edit.month, stoppedUntil),
                  )
                : rerouted;

        return parts.filter(
            (part) => (part.untilMonth ?? '9999-99') >= firstMonth,
        );
    });
}

function occurrenceIn(
    line: ForecastLine,
    month: string,
    amount: number,
    startDate: string,
): ForecastOccurrence {
    const usual = onDay(`${month}-01`, Number(line.anchorDate.slice(8, 10)));
    const date = usual < startDate ? startDate : usual;

    return {
        itemId: line.id,
        accountId: line.definition.accountId,
        destinationAccountId: line.definition.destinationAccountId ?? null,
        date,
        occurrenceDate: date,
        amount: -amount,
    };
}

function leftThisMonth(
    line: ForecastLine,
    edit: TransferEdit,
    uncounted: ForecastUncountedMove[],
): number {
    const { fromAccountId, toAccountId, countedAfterMove } =
        transferDetails(line);
    const current = {
        from: line.definition.accountId,
        to: line.definition.destinationAccountId ?? '',
    };
    const route = edit.accounts ?? current;
    const counted = countedAfterMove ?? 0;
    const planned = edit.amount ?? Math.abs(line.current.planned ?? 0);
    const left = Math.max(
        planned - (Math.abs(line.current.real ?? 0) - counted),
        0,
    );

    if (route.from === fromAccountId && route.to === toAccountId) {
        return left;
    }

    const alreadyThere =
        uncounted.find(
            (move) =>
                move.fromAccountId === route.from &&
                move.toAccountId === route.to,
        )?.amount ?? 0;
    // What this transfer already counted there is no longer in the server's list.
    const itsOwn =
        route.from === current.from && route.to === current.to ? counted : 0;

    return Math.max(left - alreadyThere - itsOwn, 0);
}

function editedOccurrences(
    occurrences: ForecastOccurrence[],
    line: ForecastLine,
    edit: TransferEdit,
    months: string[],
    startDate: string,
    uncounted: ForecastUncountedMove[],
): ForecastOccurrence[] {
    const isRefigured = (month: string) =>
        (edit.amount !== null && setsFigureIn(edit, month)) ||
        (edit.accounts !== null && month === months[0] && month === edit.month);
    const leftIn = (month: string) =>
        month === months[0]
            ? leftThisMonth(line, edit, uncounted)
            : (edit.amount ?? 0);
    const own = occurrences.filter(
        (occurrence) => occurrence.itemId === line.id,
    );
    const figured = [
        ...own.filter((occurrence) => !isRefigured(monthKey(occurrence.date))),
        ...months
            .filter((month) => isRefigured(month) && leftIn(month) > 0)
            .map((month) => {
                const existing = own.find(
                    (occurrence) => monthKey(occurrence.date) === month,
                );

                return existing
                    ? { ...existing, amount: -leftIn(month) }
                    : occurrenceIn(line, month, leftIn(month), startDate);
            }),
    ];
    const accounts = edit.accounts;

    return [
        ...occurrences.filter((occurrence) => occurrence.itemId !== line.id),
        ...figured.map((occurrence) =>
            accounts !== null && monthKey(occurrence.date) >= edit.month
                ? {
                      ...occurrence,
                      accountId: accounts.from,
                      destinationAccountId: accounts.to,
                  }
                : occurrence,
        ),
    ];
}

export function withTransferEdit(
    input: ProjectionInput,
    line: ForecastLine,
    edit: TransferEdit,
    months: string[],
    uncounted: ForecastUncountedMove[] = [],
): ProjectionInput {
    const following = (input.followingTransfers ?? []).some(
        (transfer) => transfer.itemId === line.id,
    );

    if (!following) {
        return {
            ...input,
            occurrences: editedOccurrences(
                input.occurrences,
                line,
                edit,
                months,
                input.startDate,
                uncounted,
            ),
        };
    }

    return {
        ...input,
        occurrences: input.occurrences.filter(
            (occurrence) =>
                !(occurrence.followsIncome && occurrence.itemId === line.id),
        ),
        followingTransfers: editedFollowing(
            input.followingTransfers ?? [],
            line.id,
            edit,
            months[0],
        ),
    };
}
