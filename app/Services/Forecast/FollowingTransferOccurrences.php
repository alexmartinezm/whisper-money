<?php

namespace App\Services\Forecast;

use App\Services\Forecast\Data\CalendarMonth;
use App\Services\Forecast\Data\FollowingTransfer;
use App\Services\Forecast\Data\MonthlyEstimate;
use App\Services\Forecast\Data\Occurrence;
use App\Services\Forecast\Data\ProjectionInput;

/**
 * Works out what the transfers that follow income move, from the income of
 * the projection input itself (sync adaptation, see
 * IncomeFollowingTransfers): each day income lands in a transfer's account,
 * its share of that day's income moves on, and on the start date what it
 * still had to move of income already received. The income is the concrete
 * income of the account's lines and its income estimates, each on the day
 * the projector lands it; an estimate without a day is spread over the
 * month, so it counts on the month's last day, when all of it has landed.
 * Several transfers out of one account never move more than landed.
 *
 * The occurrences already in the input for those transfers are replaced, so
 * running it on its own result changes nothing, and an edit of the income
 * moves what follows it. It also says how much of each month's estimated
 * income was moved on, which the month's pessimistic minimum reads (see
 * MonthAccumulator). In integer minor units:
 * resources/js/lib/forecast/following.ts is its port, and
 * tests/Fixtures/forecast-following-parity.json keeps the two in step.
 */
final class FollowingTransferOccurrences
{
    /**
     * The input's occurrences, with those of its following transfers
     * worked out again from its income, and the estimated income they moved
     * on.
     *
     * @return array{occurrences: list<Occurrence>, estimated: array<string, array<string, int>>} `estimated` by account id, then `Y-m` month.
     */
    public function derive(ProjectionInput $input): array
    {
        if ($input->followingTransfers === []) {
            return ['occurrences' => $input->occurrences, 'estimated' => []];
        }

        $bySource = [];
        $ids = [];

        foreach ($input->followingTransfers as $transfer) {
            $bySource[$transfer->accountId][] = $transfer;
            $ids[$transfer->itemId] = true;
        }

        $kept = array_values(array_filter($input->occurrences, fn (Occurrence $occurrence): bool => ! ($occurrence->followsIncome && isset($ids[$occurrence->itemId]))));
        $income = $this->incomeByDay($input, $kept, $bySource);
        $derived = [];
        $estimated = [];

        foreach ($bySource as $accountId => $transfers) {
            $days = $income[$accountId] + [$input->startDate => ['lines' => 0, 'estimates' => 0]];
            ksort($days);

            foreach ($days as $date => $landed) {
                $pending = $date === $input->startDate;
                [$occurrences, $moved] = $this->moved($transfers, (string) $date, $landed, $pending);
                array_push($derived, ...$occurrences);
                $month = ForecastCalendar::monthKey((string) $date);
                $estimated[$accountId][$month] = ($estimated[$accountId][$month] ?? 0) + $moved;
            }
        }

        return ['occurrences' => [...$kept, ...$derived], 'estimated' => $estimated];
    }

    /**
     * The income landing in each account a following transfer leaves: its
     * lines' and its estimates', apart.
     *
     * @param  list<Occurrence>  $occurrences
     * @param  array<string, list<FollowingTransfer>>  $bySource
     * @return array<string, array<string, array{lines: int, estimates: int}>> By account id, then `Y-m-d`.
     */
    private function incomeByDay(ProjectionInput $input, array $occurrences, array $bySource): array
    {
        $income = array_fill_keys(array_keys($bySource), []);

        foreach ($occurrences as $occurrence) {
            if (isset($bySource[$occurrence->accountId]) && ! $occurrence->isTransfer() && $occurrence->amount > 0) {
                $income[$occurrence->accountId][$occurrence->date] ??= ['lines' => 0, 'estimates' => 0];
                $income[$occurrence->accountId][$occurrence->date]['lines'] += $occurrence->amount;
            }
        }

        foreach ($input->estimates as $estimate) {
            if (isset($bySource[$estimate->accountId]) && $estimate->isIncome() && $estimate->amount > 0) {
                $date = $this->landingDate($estimate, $input->startDate);
                $income[$estimate->accountId][$date] ??= ['lines' => 0, 'estimates' => 0];
                $income[$estimate->accountId][$date]['estimates'] += $estimate->amount;
            }
        }

        return $income;
    }

    /**
     * The day an income estimate lands, where the projector puts it: on its
     * day, clamped to the month and, in the start month, to the days left.
     */
    private function landingDate(MonthlyEstimate $estimate, string $startDate): string
    {
        $month = CalendarMonth::startingOn($estimate->month === ForecastCalendar::monthKey($startDate) ? $startDate : $estimate->month.'-01');

        return $month->date(max(min($estimate->day ?? $month->lastDay, $month->lastDay), $month->firstDay));
    }

    /**
     * What each transfer out of an account moves of a day's income, in
     * their order: its share, and never more than the others left; with
     * `$pending`, also what it still had to move. A transfer moves nothing
     * outside its months: the income then stays in the account. Returned
     * with how much of the day's estimated income moved on.
     *
     * @param  list<FollowingTransfer>  $transfers
     * @param  array{lines: int, estimates: int}  $landed
     * @return array{0: list<Occurrence>, 1: int}
     */
    private function moved(array $transfers, string $date, array $landed, bool $pending): array
    {
        $income = $landed['lines'] + $landed['estimates'];
        $left = $income;
        $occurrences = [];
        $estimated = 0;
        $month = ForecastCalendar::monthKey($date);

        foreach ($transfers as $transfer) {
            if (! $transfer->movesIn($month)) {
                continue;
            }

            $part = min($transfer->shareOf($income), $left);
            $amount = $part + ($pending ? max($transfer->pending, 0) : 0);
            $left -= $part;
            $estimated += min($transfer->shareOf($landed['estimates']), $part);

            if ($amount > 0) {
                $occurrences[] = new Occurrence($transfer->itemId, $transfer->accountId, $transfer->destinationAccountId, $date, $date, -$amount, true);
            }
        }

        return [$occurrences, $estimated];
    }
}
