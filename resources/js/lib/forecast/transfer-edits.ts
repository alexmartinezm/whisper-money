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
} from '@/types/forecast';

/**
 * What the sheet of a usual transfer between the user's accounts does to
 * the projection input, applied on the client so the sheet can say what the
 * change does to the lowest balance and the page answers at once (fork-only).
 * It mirrors rust/src/services/forecast/transfer_adjustments.rs for the edit
 * the sheet makes; the server's answer replaces it when it lands.
 */

/**
 * What a cell of a usual transfer opens: its sheet, in every month it has a
 * figure in, a stopped one included.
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
    /** The first `Y-m` month the edit covers. */
    month: string;
    /** The months the figure covers; the accounts always change from the month on. */
    scope: EstimateScope;
    /** The month's figure, positive; zero stops the transfer, null leaves it as it is. */
    amount: number | null;
    /** The accounts it moves between instead, or null to leave them. */
    accounts: { from: string; to: string } | null;
}

const previousMonth = (month: string) =>
    monthKey(monthStart(`${month}-01`, -1));

const nextMonth = (month: string) => monthKey(monthStart(`${month}-01`, 1));

/** Whether the figure of an edit covers a month. */
function setsFigureIn(edit: TransferEdit, month: string): boolean {
    return edit.scope === 'month' ? month === edit.month : month >= edit.month;
}

/** The part of a following transfer's months inside `from`–`until` (both inclusive, null open), or null when none is. */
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

/** A following transfer outside the months `from`–`until` of an edit: what is left of it before and after them. */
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

/**
 * The definitions of a transfer that follows income after an edit: the
 * months the user stops leave them, and from the month the accounts change
 * the share of each income moves on to the new one.
 */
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

        // A part that ends before the first month shown moves nothing.
        return parts.filter(
            (part) => (part.untilMonth ?? '9999-99') >= firstMonth,
        );
    });
}

/** One occurrence of the transfer in a month it had none in, on its usual day. */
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

/**
 * The occurrences of a transfer with a day and a figure of its own after an
 * edit. In the month in progress only what the figure has left after what
 * already moved is still to move.
 */
function editedOccurrences(
    occurrences: ForecastOccurrence[],
    line: ForecastLine,
    edit: TransferEdit,
    months: string[],
    startDate: string,
): ForecastOccurrence[] {
    const moved = Math.abs(line.current.real ?? 0);
    const leftIn = (month: string) =>
        month === months[0]
            ? Math.max((edit.amount ?? 0) - moved, 0)
            : (edit.amount ?? 0);
    const own = occurrences.filter(
        (occurrence) => occurrence.itemId === line.id,
    );
    const figured =
        edit.amount === null
            ? own
            : [
                  ...own.filter(
                      (occurrence) =>
                          !setsFigureIn(edit, monthKey(occurrence.date)),
                  ),
                  ...months
                      .filter(
                          (month) =>
                              setsFigureIn(edit, month) && leftIn(month) > 0,
                      )
                      .map((month) => {
                          const existing = own.find(
                              (occurrence) =>
                                  monthKey(occurrence.date) === month,
                          );

                          return existing
                              ? { ...existing, amount: -leftIn(month) }
                              : occurrenceIn(
                                    line,
                                    month,
                                    leftIn(month),
                                    startDate,
                                );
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

/**
 * The projection input after an edit of a usual transfer. `months` are the
 * `Y-m` months shown, the month in progress first.
 */
export function withTransferEdit(
    input: ProjectionInput,
    line: ForecastLine,
    edit: TransferEdit,
    months: string[],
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
            ),
        };
    }

    return {
        ...input,
        // The engine works a following transfer's occurrences out from its definitions.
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
