<?php

namespace App\Services\Forecast;

use App\Services\Forecast\Data\FollowingTransfer;

/**
 * Matches what left an account against the income that had just landed in
 * it, for IncomeFollowingTransfers (sync adaptation): every income is
 * landed first, then each transfer out takes what the days up to it still
 * hold, each unit of income once.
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

    /** @var array<string, int> By `from|to` pair. */
    private array $moved = [];

    /** @var array<string, int> By `from|to` pair. */
    private array $covered = [];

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

        if ($teaches && $date >= $this->from && $date <= ForecastCalendar::addDays($this->to, IncomeFollowingTransfers::DAYS_AFTER_INCOME)) {
            $this->moved[$pair] = ($this->moved[$pair] ?? 0) + ($date <= $this->to ? $amount : $learnt);
            $this->covered[$pair] = ($this->covered[$pair] ?? 0) + $learnt;
        }
    }

    /**
     * Takes up to `$amount` from what landed in the account in the days up
     * to `$date` and is still there, and returns how much of it was income
     * of the months learnt from.
     */
    private function take(string $pair, string $accountId, string $date, int $amount): int
    {
        $earliest = ForecastCalendar::addDays($date, -IncomeFollowingTransfers::DAYS_AFTER_INCOME);
        $taken = 0;
        $learnt = 0;

        foreach ($this->left[$accountId] ?? [] as $day => $left) {
            if ($day < $earliest || $day > $date) {
                continue;
            }

            $part = min($left, $amount - $taken);
            $this->left[$accountId][$day] -= $part;
            $this->taken[$pair][$day] = ($this->taken[$pair][$day] ?? 0) + $part;
            $this->received[$accountId] += $day < $this->from ? $part : 0;
            $learnt += $day <= $this->to ? $part : 0;
            $taken += $part;
        }

        return $learnt;
    }

    /**
     * The pairs every transfer of which was income just landed, moved on,
     * and that nothing came back through: the share of the account's income
     * each moved, in millionths, and what it still has to move of the
     * income of the last days before `$startDate`. A pair with money going
     * both ways is netted by TransferEstimator, which a share of the income
     * cannot say, so it stays as upstream projects it.
     *
     * @return array<string, array{sharePpm: int, pending: int}> By `from|to` pair.
     */
    public function following(string $startDate): array
    {
        $following = [];

        foreach ($this->moved as $pair => $amount) {
            [$accountId, $destinationId] = explode('|', $pair);

            if ($amount > 0 && $this->covered[$pair] === $amount && ($this->moved[$destinationId.'|'.$accountId] ?? 0) === 0) {
                $sharePpm = self::millionths($amount, $this->received[$accountId]);
                $following[$pair] = ['sharePpm' => $sharePpm, 'pending' => $this->pending($pair, $accountId, $sharePpm, $startDate)];
            }
        }

        return $following;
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
     * landed in the last days, as far as that income is still there: older
     * income it left alone stays, and what another pair took is gone.
     */
    private function pending(string $pair, string $accountId, int $sharePpm, string $startDate): int
    {
        $earliest = ForecastCalendar::addDays($startDate, -IncomeFollowingTransfers::DAYS_AFTER_INCOME);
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
