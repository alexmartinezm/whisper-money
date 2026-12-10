<?php

namespace App\Services\Forecast;

use App\Services\Forecast\Data\FollowingTransfer;

/**
 * Matches what left an account against the income that had just landed in
 * it, for IncomeFollowingTransfers (sync adaptation): every income is
 * landed first, then each transfer out takes what the days up to it still
 * hold, each unit of income once.
 *
 * A transfer reaches the income of the DAYS_AFTER_INCOME days up to it.
 * When it moves some of that on, it also reaches, up to
 * MAX_DAYS_AFTER_INCOME days back, the income that waited for it: a day's
 * income no transfer of its pair has gone by since, and only whole. So an
 * income that waits for the next one and leaves with it was moved on too,
 * while what a transfer left behind was left to stay, and a transfer that
 * leaves some days after a pay with no income of its own day is a standing
 * order, not that pay being moved on.
 *
 * It learns from the complete months `$from` to `$to`. A transfer on the
 * first days after `$to` counts only for the income of those months it took,
 * and income from the last days before `$from` only for the transfers of
 * those months it paid for. Later transfers and income teach nothing, but
 * are matched too, which tells what an income of the last days still has to
 * see move.
 */
final class FollowingIncomeLedger
{
    private const MILLION = 1_000_000;

    /** @var array<string, array<string, int>> By account id, then `Y-m-d`. */
    private array $landed = [];

    /** @var array<string, array<string, int>> What is still there to take. */
    private array $left = [];

    /** @var array<string, int> What each account received over the months learnt from. */
    private array $received = [];

    /** @var array<string, array<string, int>> By `from|to` pair, then `Y-m` month. */
    private array $moved = [];

    /** @var array<string, array<string, int>> What of it was income just landed. */
    private array $covered = [];

    /** @var array<string, int> What each pair took of that income in the first days after the months. */
    private array $coveredLate = [];

    /** @var array<string, string> The day of each pair's latest transfer so far. */
    private array $lastMoved = [];

    /** @var array<string, array<string, int>> What each pair took, by the day the income landed. */
    private array $taken = [];

    public function __construct(private readonly string $from, private readonly string $to) {}

    public function land(string $accountId, string $date, int $amount): void
    {
        $this->landed[$accountId][$date] = ($this->landed[$accountId][$date] ?? 0) + $amount;
        $this->left[$accountId][$date] = $this->landed[$accountId][$date];
        $this->received[$accountId] = ($this->received[$accountId] ?? 0) + ($date >= $this->from && $date <= $this->to ? $amount : 0);
    }

    /**
     * A transfer out, after every income was landed and in date order. It
     * always takes the income it moved; only one that `$teaches` counts for
     * what the pair is learnt from (a transfer from before the months
     * learnt from, or one that paid a line the user made, does not).
     */
    public function move(string $accountId, string $destinationId, string $date, int $amount, bool $teaches): void
    {
        $pair = $accountId.'|'.$destinationId;
        $learnt = $this->take($pair, $accountId, $date, $amount);
        $this->lastMoved[$pair] = $date;

        if (! $teaches || $date < $this->from) {
            return;
        }

        if ($date > $this->to) {
            $this->coveredLate[$pair] = ($this->coveredLate[$pair] ?? 0) + $learnt;

            return;
        }

        $month = ForecastCalendar::monthKey($date);
        $this->moved[$pair][$month] = ($this->moved[$pair][$month] ?? 0) + $amount;
        $this->covered[$pair][$month] = ($this->covered[$pair][$month] ?? 0) + $learnt;
    }

    /**
     * The first day whose income a transfer of the pair on `$date` may
     * reach: DAYS_AFTER_INCOME days back whatever happened, and up to
     * MAX_DAYS_AFTER_INCOME as far as the day after the pair's transfer
     * before it.
     */
    private function earliest(string $pair, string $date): string
    {
        $furthest = ForecastCalendar::addDays($date, -IncomeFollowingTransfers::MAX_DAYS_AFTER_INCOME);
        $unseen = isset($this->lastMoved[$pair]) ? ForecastCalendar::addDays($this->lastMoved[$pair], 1) : $furthest;

        return min(ForecastCalendar::addDays($date, -IncomeFollowingTransfers::DAYS_AFTER_INCOME), max($furthest, $unseen));
    }

    /**
     * Takes up to `$amount` from what landed in the account in the days up
     * to `$date` and is still there: the last DAYS_AFTER_INCOME days first
     * and, when they gave something, the days before them back to
     * earliest(), each only whole. Returns how much of it was income of
     * the months learnt from.
     */
    private function take(string $pair, string $accountId, string $date, int $amount): int
    {
        $recent = ForecastCalendar::addDays($date, -IncomeFollowingTransfers::DAYS_AFTER_INCOME);
        $taken = $this->takeBetween($pair, $accountId, $recent, $date, $amount, false);

        if ($taken !== []) {
            $taken += $this->takeBetween($pair, $accountId, $this->earliest($pair, $date), ForecastCalendar::previousDay($recent), $amount - array_sum($taken), true);
        }

        $learnt = 0;

        foreach ($taken as $day => $part) {
            $this->received[$accountId] += $day < $this->from && $date >= $this->from ? $part : 0;
            $learnt += $day <= $this->to ? $part : 0;
        }

        return $learnt;
    }

    /**
     * Takes up to `$amount` from what landed in the account from `$first`
     * to `$last` and is still there, the oldest first; with `$whole`, a
     * day's income only when all that is left of it fits.
     *
     * @return array<string, int> What it took, by the day the income landed.
     */
    private function takeBetween(string $pair, string $accountId, string $first, string $last, int $amount, bool $whole): array
    {
        $taken = [];

        foreach ($this->left[$accountId] ?? [] as $day => $left) {
            $part = min($left, $amount - array_sum($taken));

            if ($day < $first || $day > $last || $part === 0 || ($whole && $part < $left)) {
                continue;
            }

            $this->left[$accountId][$day] -= $part;
            $this->taken[$pair][$day] = ($this->taken[$pair][$day] ?? 0) + $part;
            $taken[$day] = $part;
        }

        return $taken;
    }

    /**
     * The pairs whose transfers were income just landed, moved on: the
     * share of the account's income each moved, in millionths, and what it
     * still has to move of the income of the last days before `$startDate`.
     * Money that came back the other way says nothing here: that way is a
     * pair of its own, and TransferEstimator projects it apart.
     *
     * @return array<string, array{sharePpm: int, pending: int}> By `from|to` pair.
     */
    public function following(string $startDate): array
    {
        $following = [];

        foreach (array_keys($this->moved) as $pair) {
            $accountId = explode('|', $pair)[0];
            $covered = array_sum($this->covered[$pair]) + ($this->coveredLate[$pair] ?? 0);

            if ($covered > 0 && $this->usualExcess($pair) === 0) {
                $sharePpm = self::millionths($covered, $this->received[$accountId]);
                $following[$pair] = ['sharePpm' => $sharePpm, 'pending' => $this->pending($pair, $accountId, $sharePpm, $startDate)];
            }
        }

        return $following;
    }

    /**
     * What the pair's transfers took beyond the income just landed in the
     * middle one of the months it moved something, the higher of the two
     * middle ones when they are even. Zero says the pair follows income:
     * one month out of three that took more is left out, as a median
     * leaves it out, and the share is learnt from the income it did move.
     * Taking more as a habit is not income being moved on, and may well
     * cause a shortfall. A transfer of the first days after the months
     * counts for the share but is no month of its own: it says nothing of
     * what the month before it moved.
     */
    private function usualExcess(string $pair): int
    {
        $excess = [];

        foreach ($this->moved[$pair] as $month => $amount) {
            $excess[] = $amount - $this->covered[$pair][$month];
        }

        sort($excess);

        return $excess[intdiv(count($excess), 2)] ?? 0;
    }

    /**
     * A part of a whole in millionths, at most a million. Both are scaled
     * down first when the product would pass the top of an integer.
     */
    private static function millionths(int $part, int $whole): int
    {
        $scale = intdiv($whole, intdiv(PHP_INT_MAX, self::MILLION)) + 1;

        return min(intdiv(intdiv($part, $scale) * self::MILLION, max(intdiv($whole, $scale), 1)), self::MILLION);
    }

    /**
     * What the pair has not moved yet of its share of the income that
     * landed in the last days (those a transfer of it today would reach,
     * see earliest()), as far as that income is still there: older income
     * it left alone stays, and what another pair took is gone.
     */
    private function pending(string $pair, string $accountId, int $sharePpm, string $startDate): int
    {
        $earliest = $this->earliest($pair, $startDate);
        $pending = 0;

        foreach ($this->landed[$accountId] as $day => $amount) {
            if ($day >= $earliest && $day <= $startDate) {
                $part = min(max(FollowingTransfer::share($amount, $sharePpm) - ($this->taken[$pair][$day] ?? 0), 0), $this->left[$accountId][$day]);
                $this->left[$accountId][$day] -= $part;
                $pending += $part;
            }
        }

        return $pending;
    }
}
