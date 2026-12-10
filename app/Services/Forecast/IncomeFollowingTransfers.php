<?php

namespace App\Services\Forecast;

use App\Enums\AccountType;
use App\Enums\ForecastEstimateKind;
use App\Models\Transaction;
use App\Services\Forecast\Data\CategoryEstimate;
use App\Services\Forecast\Data\FollowingTransfer;
use App\Services\Forecast\Data\Occurrence;
use App\Services\Forecast\Data\ProjectionInput;
use App\Services\Forecast\Data\TransferEstimate;
use App\Services\Forecast\Data\TransferLeg;
use Illuminate\Support\Collection;

/**
 * The transfers that follow income: money that leaves an account because
 * income landed in it (a salary moved on to savings the day it is paid, an
 * account every payment passes through). This class is the fork's own (sync
 * adaptation): upstream lands every usual transfer whole on one day, at the
 * median of its months, which for these can fall before the income it
 * moves, and draws a shortfall that never happens.
 *
 * A pair of accounts follows income when, over the complete months
 * TransferEstimator learns from, its transfers from the first to the second
 * were income that had landed in the first within DAYS_AFTER_INCOME days,
 * moved on, with the income that had waited up to MAX_DAYS_AFTER_INCOME
 * days to leave, whole, along with it (each unit of income counts once, see
 * FollowingIncomeLedger). A month whose transfers took more than had just
 * come in is left out when it is the odd one of three, as a median leaves
 * it out; taking more as a habit, and the pair stays as upstream projects
 * it: it is not the income being moved on, and may well cause a shortfall.
 * Its share is the part of the first account's income that went on to the
 * second over those months, in millionths. The month in progress teaches
 * nothing: half a month of income says little about what follows it.
 * TransferEstimator leaves out a transfer to a credit card or a loan, which
 * is owed whatever comes in, and one out of an account the forecast does
 * not include; and it projects what comes back from the second account as a
 * transfer of its own, at its own median, instead of netting the two.
 *
 * Such a transfer is projected as it behaves: each day income lands in the
 * account, that share of it moves on, and on the first day what it still
 * had to move of the income of the last days (see
 * FollowingTransferOccurrences, which both engines run). So the amount
 * follows the income rather than a median of its own: it can never take its
 * account below where it stood, an income that does not come is not swept,
 * and an account that moves on what it receives stays level instead of
 * piling up the difference between two medians.
 */
class IncomeFollowingTransfers
{
    public const DAYS_AFTER_INCOME = 3;

    /**
     * How long an income may wait and still be income moved on, by the
     * transfer of its pair that moves on a later one.
     */
    public const MAX_DAYS_AFTER_INCOME = 10;

    /**
     * The account types a transfer into is owed, whatever the income.
     *
     * @var list<AccountType>
     */
    private const OWED = [AccountType::CreditCard, AccountType::Loan];

    public function __construct(private readonly FollowingTransferOccurrences $occurrences) {}

    public static function isOwedTo(?AccountType $destination): bool
    {
        return in_array($destination, self::OWED, true);
    }

    /**
     * The pairs of accounts whose transfers follow income, each with the
     * share of the first account's income it moved on and what it still has
     * to move of the income of the last days. Every transfer of the history
     * takes the income it moved, so no income is moved twice; only those
     * the median is learnt from teach what a pair does.
     *
     * @param  Collection<int, Transaction>  $transactions  The history the median is learnt from.
     * @param  Collection<int, Transaction>  $history  Every transaction, from twice MAX_DAYS_AFTER_INCOME days before `$from` to `$startDate`, oldest first, each with its category.
     * @param  array<string, TransferLeg>  $legs  The history's, by transaction id, see TransferPairer.
     * @param  string  $from  The first day of the complete months learnt from.
     * @param  string  $to  Their last day.
     * @return array<string, array{sharePpm: int, pending: int}> Keyed by `from|to` account ids; the share in millionths, above 0 and up to a million.
     */
    public function pairs(Collection $transactions, Collection $history, array $legs, string $from, string $to, string $startDate): array
    {
        $ledger = new FollowingIncomeLedger($from, $to);
        $teaching = $transactions->pluck('id')->flip()->all();

        foreach ($history as $transaction) {
            if ($this->isIncome($transaction, $legs)) {
                $ledger->land($transaction->account_id, $transaction->transaction_date->toDateString(), $transaction->amount);
            }
        }

        foreach ($history as $transaction) {
            $destination = ($legs[$transaction->id] ?? null)?->counterpartAccountId;

            if ($transaction->amount < 0 && $destination !== null) {
                $ledger->move($transaction->account_id, $destination, $transaction->transaction_date->toDateString(), -$transaction->amount, isset($teaching[$transaction->id]));
            }
        }

        return $ledger->following($startDate);
    }

    /**
     * Income as EstimateCalculator counts it: money in on the income side
     * that is not the other leg of a transfer.
     *
     * @param  array<string, TransferLeg>  $legs
     */
    private function isIncome(Transaction $transaction, array $legs): bool
    {
        return $transaction->amount > 0
            && EstimateCalculator::sideOf($transaction) === ForecastEstimateKind::Income
            && ! ($legs[$transaction->id] ?? null)?->isInternal();
    }

    /**
     * The transfers that follow income, as both engines work them out: one
     * per pair, moving in every month. A pair the user stopped, or moved
     * to other accounts, for some of the months (see TransferAdjustments)
     * has one for each run of months it moves in, bounded where the run
     * does not reach the first or the last month projected; outside them
     * it moves nothing, and the income stays where it landed.
     *
     * @param  iterable<TransferEstimate>  $transfers
     * @return list<FollowingTransfer>
     */
    public function definitions(iterable $transfers, string $startDate, int $horizonMonths): array
    {
        $first = ForecastCalendar::monthKey($startDate);
        $last = ForecastCalendar::monthKey(ForecastCalendar::monthStart($startDate, $horizonMonths - 1));
        $runs = [];

        foreach ($transfers as $transfer) {
            $following = $transfer->following();

            if ($following === null) {
                continue;
            }

            $run = array_key_last($runs[$following->itemId] ?? []);

            if ($run !== null && self::nextMonth($runs[$following->itemId][$run]['until']) === $transfer->month) {
                $runs[$following->itemId][$run]['until'] = $transfer->month;
            } else {
                $runs[$following->itemId][] = ['transfer' => $following, 'from' => $transfer->month, 'until' => $transfer->month];
            }
        }

        $definitions = [];

        foreach ($runs as $ofPair) {
            foreach ($ofPair as $run) {
                $definitions[] = FollowingTransfer::fromArray([
                    ...$run['transfer']->toArray(),
                    'fromMonth' => $run['from'] === $first ? null : $run['from'],
                    'untilMonth' => $run['until'] === $last ? null : $run['until'],
                ]);
            }
        }

        return $definitions;
    }

    private static function nextMonth(string $month): string
    {
        return ForecastCalendar::monthKey(ForecastCalendar::monthStart($month.'-01', 1));
    }

    /**
     * The transfers with the ones that follow income moved onto the days
     * their account's income lands, each taking its share of it. One that
     * the month's income leaves nothing for, and that moved nothing yet, is
     * dropped, unless the user adjusted it: its row then stays on the page,
     * where the adjustment can be undone.
     *
     * @param  list<TransferEstimate>  $transfers
     * @param  list<CategoryEstimate>  $estimates  Of every account the forecast includes.
     * @param  list<Occurrence>  $occurrences  The concrete lines' occurrences over the horizon.
     * @return list<TransferEstimate>
     */
    public function schedule(array $transfers, array $estimates, array $occurrences, string $startDate, int $horizonMonths): array
    {
        $definitions = $this->definitions($transfers, $startDate, $horizonMonths);

        if ($definitions === []) {
            return $transfers;
        }

        $monthly = array_map(fn (CategoryEstimate $estimate) => $estimate->toMonthlyEstimate(), $estimates);
        $landings = [];

        foreach ($this->occurrences->derive(new ProjectionInput([], $occurrences, $monthly, $startDate, $horizonMonths, $definitions))['occurrences'] as $occurrence) {
            if ($occurrence->followsIncome) {
                $landings[$occurrence->itemId][ForecastCalendar::monthKey($occurrence->date)][] = ['date' => $occurrence->date, 'amount' => -$occurrence->amount];
            }
        }

        $scheduled = [];

        foreach ($transfers as $transfer) {
            $landed = $transfer->following() === null ? $transfer : $transfer->landingOn($landings[$transfer->key()][$transfer->month] ?? []);

            if ($landed->amount > 0 || $landed->moved > 0 || $landed->adjusted) {
                $scheduled[] = $landed;
            }
        }

        return $scheduled;
    }
}
