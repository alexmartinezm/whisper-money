<?php

namespace App\Services\Forecast;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Forecast\Data\CalendarMonth;
use App\Services\Forecast\Data\TransferEstimate;
use App\Services\Forecast\Data\TransferLeg;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the user usually moves between their own accounts each month: the
 * salary landing in one account and part of it going on to the one the card
 * is paid from, a monthly saving, a contribution to an index fund.
 *
 * Transfers are the pairs TransferPairer finds over every account of the
 * space, read the way EstimateCalculator reads its history (what paid a
 * line the forecast still projects, or was marked a one-off, is left out,
 * so a manual transfer line is never counted twice). For each pair of
 * accounts, each month nets what went one way against what came back; the
 * figure is the median of the three complete months before the start (only
 * those since both accounts' first transaction), and it goes the way the
 * median says. A pair whose median is zero moves nothing. It lands whole on
 * its usual day (see EstimateTiming::incomeDay()), clamped to the month
 * and, in the start month, to the days left, and that month only moves what
 * is left after what already went.
 *
 * A pair counts when one of its accounts is in the forecast: a transfer to
 * a card, a loan or a house it leaves out is money leaving it (paying off
 * the card each month becomes an outflow of the checking account it is paid
 * from), one from them is money coming in. A transfer whose other leg is
 * not in the app is not internal; it stays in its category, see
 * EstimateCalculator.
 *
 * Sync adaptation: a pair whose transfers follow income carries the share
 * of the income it moves on (`incomeSharePpm`), unless the money is owed to
 * a card or a loan; see IncomeFollowingTransfers, which then moves it with
 * the income instead of at this median. Its two ways are not netted: a
 * share of the income cannot say what comes back, so what comes back is an
 * estimate of its own, the median of what came back each month, on its own
 * usual day.
 */
class TransferEstimator
{
    private const MEDIAN_MONTHS = 3;

    public function __construct(
        private readonly ForecastHistory $history,
        private readonly TransferPairer $pairer,
        private readonly EstimateTiming $timing,
        private readonly IncomeFollowingTransfers $following,
    ) {}

    /**
     * @param  Collection<int, Account>  $included  Every account of the space the forecast includes.
     * @return list<TransferEstimate>
     */
    public function estimate(User $user, string $spaceId, Collection $included, string $startDate, int $horizonMonths): array
    {
        $transactions = $this->history->estimableTransactions($user, $spaceId, ForecastCalendar::monthStart($startDate, -self::MEDIAN_MONTHS), $startDate);
        $legs = $this->pairer->pair($transactions);
        $moves = $this->movesByPair($transactions, $legs, $included);

        if ($moves === []) {
            return [];
        }

        $accountIds = $this->accountIdsOf($moves);
        $firstDates = $this->history->firstTransactionDates($user, $accountIds);
        // An account named on the device only reads as '' (sync adaptation).
        $accounts = Account::query()->where('user_id', $user->id)->whereIn('id', $accountIds)->get(['id', 'name', 'name_iv', 'type'])->keyBy('id');
        $names = $accounts->map(fn (Account $account): string => $account->readableName())->all();
        $following = $this->followingPairs($user, $spaceId, $startDate, $transactions, $included, $accounts);
        $following = $this->usuallyMoving($following, $transactions, $legs, $included, $startDate, $firstDates);
        $moves = $following === [] ? $moves : $this->movesByPair($transactions, $legs, $included, $following);
        $estimates = [];

        foreach ($moves as $pair => $byMonthAndDay) {
            [$from, $to] = explode('|', (string) $pair);
            $pastMonths = $this->pastMonthsOf((string) $pair, $startDate, $firstDates);
            $median = $this->median($byMonthAndDay, $pastMonths);

            if ($median < 0) {
                [$from, $to, $median] = [$to, $from, -$median];
                $byMonthAndDay = array_map(fn (array $byDay): array => array_map(fn (int $amount): int => -$amount, $byDay), $byMonthAndDay);
            }

            if ($median > 0) {
                $moved = max(array_sum($byMonthAndDay[ForecastCalendar::monthKey($startDate)] ?? []), 0);
                $day = $this->timing->incomeDay($byMonthAndDay, $pastMonths) ?? 1;
                $pairNames = [(string) ($names[$from] ?? ''), (string) ($names[$to] ?? '')];

                array_push($estimates, ...$this->monthly($from, $to, $pairNames, $median, $moved, $day, $startDate, $horizonMonths, $following[$from.'|'.$to] ?? null));
            }
        }

        return $estimates;
    }

    /**
     * The pairs whose transfers follow income (sync adaptation, see
     * IncomeFollowingTransfers), learnt from the complete months before the
     * start and read against every income up to it, what paid a line the
     * user made included. The history starts twice as far back as a
     * transfer reaches: a transfer of the days before the months then finds
     * all the income it could take, so it takes none that a transfer of the
     * months moved. Only a pair leaving an account the forecast
     * includes counts, since the transfer then moves with that account's
     * projected income, and never one that pays a card or a loan.
     *
     * @param  Collection<int, Transaction>  $transactions  The history the median is learnt from.
     * @param  Collection<int, Account>  $included
     * @param  Collection<string, Account>  $accounts  Every account a pair names, by id.
     * @return array<string, array{sharePpm: int, pending: int}> Keyed by `from|to` account ids: the share of the income each moves on, in millionths, and what it still has to move.
     */
    private function followingPairs(User $user, string $spaceId, string $startDate, Collection $transactions, Collection $included, Collection $accounts): array
    {
        $from = ForecastCalendar::monthStart($startDate, -self::MEDIAN_MONTHS);
        $to = ForecastCalendar::previousDay(ForecastCalendar::monthStart($startDate));
        $history = $this->history->transactions($user, $spaceId, ForecastCalendar::addDays($from, -2 * IncomeFollowingTransfers::MAX_DAYS_AFTER_INCOME), $startDate);
        $includedIds = array_flip($included->modelKeys());

        return array_filter(
            $this->following->pairs($transactions, $history, $this->pairer->pair($history), $from, $to, $startDate),
            function (string $pair) use ($includedIds, $accounts): bool {
                [$source, $destination] = explode('|', $pair);

                return isset($includedIds[$source]) && ! IncomeFollowingTransfers::isOwedTo($accounts->get($destination)?->type);
            },
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * The pairs that follow income and have a median of their own way to
     * move: one whose way moved in too few months has no estimate to carry
     * its share, so its two accounts stay netted, as upstream projects
     * them (sync adaptation).
     *
     * @param  array<string, array{sharePpm: int, pending: int}>  $following
     * @param  Collection<int, Transaction>  $transactions  The history the median is learnt from.
     * @param  array<string, TransferLeg>  $legs  By transaction id.
     * @param  Collection<int, Account>  $included
     * @param  array<string, string>  $firstDates  `Y-m-d` by account id.
     * @return array<string, array{sharePpm: int, pending: int}>
     */
    private function usuallyMoving(array $following, Collection $transactions, array $legs, Collection $included, string $startDate, array $firstDates): array
    {
        if ($following === []) {
            return [];
        }

        $moves = $this->movesByPair($transactions, $legs, $included, $following);

        return array_filter(
            $following,
            fn (string $pair): bool => $this->median($moves[$pair] ?? [], $this->pastMonthsOf($pair, $startDate, $firstDates)) > 0,
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * What moved between each pair of accounts, at least one of them
     * included, by month and day. A pair is keyed by its two account ids in
     * order, and an amount is positive when it went from the first to the
     * second. Two accounts with a way that follows income are two pairs,
     * one each way, never netted (sync adaptation).
     *
     * @param  Collection<int, Transaction>  $transactions  The history the median is learnt from.
     * @param  array<string, TransferLeg>  $legs  By transaction id.
     * @param  Collection<int, Account>  $included
     * @param  array<string, mixed>  $following  The pairs that follow income, keyed by `from|to` account ids.
     * @return array<string, array<string, array<int, int>>> By pair, `Y-m` month, then day.
     */
    private function movesByPair(Collection $transactions, array $legs, Collection $included, array $following = []): array
    {
        $includedIds = array_flip($included->modelKeys());
        $moves = [];

        foreach ($transactions as $transaction) {
            $from = $transaction->account_id;
            $to = ($legs[$transaction->id] ?? null)?->counterpartAccountId;

            if ($transaction->amount >= 0 || $to === null || (! isset($includedIds[$from]) && ! isset($includedIds[$to]))) {
                continue;
            }

            $forward = strcmp($from, $to) < 0 || isset($following[$from.'|'.$to]) || isset($following[$to.'|'.$from]);
            $pair = $forward ? $from.'|'.$to : $to.'|'.$from;
            $date = $transaction->transaction_date->toDateString();
            $month = ForecastCalendar::monthKey($date);
            $day = (int) substr($date, 8, 2);
            $moves[$pair][$month][$day] = ($moves[$pair][$month][$day] ?? 0) + ($forward ? -$transaction->amount : $transaction->amount);
        }

        return $moves;
    }

    /**
     * Every account a pair of the moves names.
     *
     * @param  array<string, mixed>  $moves  Keyed by pair, see movesByPair().
     * @return list<string>
     */
    private function accountIdsOf(array $moves): array
    {
        $ids = [];

        foreach (array_keys($moves) as $pair) {
            array_push($ids, ...explode('|', (string) $pair));
        }

        return array_values(array_unique($ids));
    }

    /**
     * The months a pair's median is taken over: those since both its
     * accounts' first transaction.
     *
     * @param  array<string, string>  $firstDates  `Y-m-d` by account id.
     * @return list<string>
     */
    private function pastMonthsOf(string $pair, string $startDate, array $firstDates): array
    {
        [$from, $to] = explode('|', $pair);

        return $this->pastMonths($startDate, max($firstDates[$from] ?? $startDate, $firstDates[$to] ?? $startDate));
    }

    /**
     * The complete months before the start the median is taken over: the
     * last three, from the month of `$firstDate` on.
     *
     * @return list<string>
     */
    private function pastMonths(string $startDate, string $firstDate): array
    {
        $first = ForecastCalendar::monthKey($firstDate);

        return array_values(array_filter(
            array_map(fn (int $offset): string => ForecastCalendar::monthKey(ForecastCalendar::monthStart($startDate, $offset)), range(-self::MEDIAN_MONTHS, -1)),
            fn (string $month): bool => $month >= $first,
        ));
    }

    /**
     * The median of what each month netted, a month without a transfer
     * counting as zero.
     *
     * @param  array<string, array<int, int>>  $byMonthAndDay
     * @param  list<string>  $pastMonths
     */
    private function median(array $byMonthAndDay, array $pastMonths): int
    {
        if ($pastMonths === []) {
            return 0;
        }

        return (int) round(collect($pastMonths)->map(fn (string $month): int => array_sum($byMonthAndDay[$month] ?? []))->median());
    }

    /**
     * One estimate per month of the horizon with something to move or that
     * already moved something.
     *
     * @param  array{string, string}  $names  The accounts' names, from first.
     * @param  array{sharePpm: int, pending: int}|null  $following  Set when the pair follows income (sync adaptation).
     * @return list<TransferEstimate>
     */
    private function monthly(string $from, string $to, array $names, int $median, int $moved, int $day, string $startDate, int $horizonMonths, ?array $following): array
    {
        $estimates = [];

        for ($offset = 0; $offset < $horizonMonths; $offset++) {
            $month = CalendarMonth::startingOn($offset === 0 ? $startDate : ForecastCalendar::monthStart($startDate, $offset));
            $alreadyMoved = $offset === 0 ? $moved : 0;
            $amount = max($median - $alreadyMoved, 0);

            if ($amount > 0 || $alreadyMoved > 0) {
                $estimates[] = new TransferEstimate($from, $to, $names[0], $names[1], $month->key, $amount, $median, $alreadyMoved, $month->date(max(min($day, $month->lastDay), $month->firstDay)), $following['sharePpm'] ?? null, [], $following['pending'] ?? 0);
            }
        }

        return $estimates;
    }
}
