<?php

namespace App\Services\Forecast;

use App\Models\Account;
use App\Models\ForecastTransferAdjustment;
use App\Models\User;
use App\Services\Forecast\Data\TransferEstimate;
use Illuminate\Support\Collection;

/**
 * The user's own word on the usual transfers between their accounts, laid
 * over what TransferEstimator learns from the history. This class is the
 * fork's own: upstream shows those transfers and lets nobody change them,
 * so one the user has stopped, or now makes from another account, kept
 * being projected, warned about and covered with a suggested transfer until
 * three months of history said otherwise.
 *
 * An adjustment is kept under the pair of accounts the history is on, for a
 * range of months, and says one thing: the month's figure (zero stops the
 * transfer), or the accounts it moves between instead. For each month the
 * one that covers it and starts latest counts, a figure and the accounts
 * each on their own. The history is read as before; only the estimates
 * change, so an adjustment whose pair the history no longer moves does
 * nothing, and the page goes back to the history once its rows are gone.
 *
 * A transfer moved to other accounts keeps all it learnt: its day, its
 * figure, the share of the income it moves on and what it still has to
 * move. In the month in progress it also counts what already went between
 * the new accounts, each payment once, unless they have an estimate of
 * their own that counts it. One that follows income (see IncomeFollowingTransfers) takes no
 * figure, since its amount is a share of each income, and keeps the account
 * the income lands in: it can be stopped, or sent somewhere else. Stopped,
 * it moves nothing and its income stays where it landed.
 *
 * ForecastPlanBuilder runs it between the estimator and the income
 * schedule, so the page, the stored alerts, the suggested transfer, the MCP
 * tool and Cashflow's card all read the adjusted transfers.
 */
class TransferAdjustments
{
    public function __construct(
        private readonly ForecastHistory $history,
        private readonly TransferPairer $pairer,
    ) {}

    /**
     * @param  list<TransferEstimate>  $estimates  What the history says, one per pair and month.
     * @return list<TransferEstimate>
     */
    public function apply(User $user, string $spaceId, array $estimates, string $startDate): array
    {
        $byPair = $estimates === [] ? [] : $this->byPair($user, $spaceId);

        if ($byPair === []) {
            return $estimates;
        }

        $accounts = $this->newAccounts($user, $spaceId, $byPair);
        $startMonth = ForecastCalendar::monthKey($startDate);
        $counted = $this->pairsCountedIn($estimates, $startMonth);
        $moved = null;
        // What already went between the accounts a transfer is moved to, this month, and no estimate counts:
        // each transfer moved there takes what it has left to move, at the user's figure when they set one,
        // so the same payment never pays two and a stopped transfer takes none.
        $alreadyMoved = function (TransferEstimate $estimate, string $pair) use (&$moved, $counted, $startMonth, $startDate, $user, $spaceId): int {
            if ($estimate->month !== $startMonth || isset($counted[$pair])) {
                return 0;
            }

            $moved ??= $this->movedSince(ForecastCalendar::monthStart($startDate), $startDate, $user, $spaceId);
            $taken = min($moved[$pair] ?? 0, $estimate->amount);
            $moved[$pair] = ($moved[$pair] ?? 0) - $taken;

            return $taken;
        };
        $adjusted = [];

        foreach ($estimates as $estimate) {
            $rows = $byPair[self::pair($estimate->fromAccountId, $estimate->toAccountId)] ?? [];
            $route = self::routeOf($estimate, self::covering($rows, $estimate->month, true), $accounts);

            if ($route !== null) {
                $names = [$accounts->get($route[0])?->readableName() ?? $estimate->fromAccountName, $accounts->get($route[1])?->readableName() ?? ''];
                $estimate = $estimate->movedTo($route[0], $route[1], $names);
            }

            // The figure first: what already moved is counted against what the month really plans.
            $estimate = self::figured($estimate, self::covering($rows, $estimate->month, false));
            $adjusted[] = $route === null ? $estimate : $estimate->paid($alreadyMoved($estimate, self::pair(...$route)));
        }

        return $adjusted;
    }

    /**
     * The user's adjustments by the pair they are kept under, the latest
     * start first.
     *
     * @return array<string, list<ForecastTransferAdjustment>>
     */
    private function byPair(User $user, string $spaceId): array
    {
        $byPair = [];
        $adjustments = ForecastTransferAdjustment::query()
            ->where('user_id', $user->id)
            ->forSpace($spaceId)
            ->orderByDesc('starts_on')
            ->orderByDesc('created_at')
            ->get();

        foreach ($adjustments as $adjustment) {
            $byPair[self::pair($adjustment->from_account_id, $adjustment->to_account_id)][] = $adjustment;
        }

        return $byPair;
    }

    /**
     * The accounts the adjustments move a transfer to: the user's own, in
     * the space. One that is gone, or left the space, takes its adjustment
     * with it.
     *
     * @param  array<string, list<ForecastTransferAdjustment>>  $byPair
     * @return Collection<string, Account> By id.
     */
    private function newAccounts(User $user, string $spaceId, array $byPair): Collection
    {
        $ids = [];

        foreach ($byPair as $adjustments) {
            foreach ($adjustments as $adjustment) {
                array_push($ids, $adjustment->new_from_account_id, $adjustment->new_to_account_id);
            }
        }

        $ids = array_values(array_unique(array_filter($ids)));

        if ($ids === []) {
            return new Collection;
        }

        // An account named on the device only reads as ''.
        return Account::query()->where('user_id', $user->id)->forSpace($spaceId)->whereKey($ids)->get(['id', 'name', 'name_iv', 'type'])->keyBy('id');
    }

    /**
     * The adjustment that counts for a month: the latest start that covers
     * it, among those that change the accounts or those that set the figure.
     *
     * @param  list<ForecastTransferAdjustment>  $adjustments  Latest start first.
     */
    private static function covering(array $adjustments, string $month, bool $accounts): ?ForecastTransferAdjustment
    {
        foreach ($adjustments as $adjustment) {
            if ($adjustment->changesAccounts() === $accounts && $adjustment->covers($month)) {
                return $adjustment;
            }
        }

        return null;
    }

    /**
     * The accounts an adjustment moves the estimate to, or null when it
     * stays where it is. A transfer that follows income keeps the account
     * its income lands in.
     *
     * @param  Collection<string, Account>  $accounts
     * @return array{0: string, 1: string}|null From, to.
     */
    private static function routeOf(TransferEstimate $estimate, ?ForecastTransferAdjustment $adjustment, Collection $accounts): ?array
    {
        if ($adjustment === null) {
            return null;
        }

        $from = $estimate->followsIncome() ? $estimate->fromAccountId : (string) $adjustment->new_from_account_id;
        $to = (string) $adjustment->new_to_account_id;
        $known = ($from === $estimate->fromAccountId || $accounts->has($from)) && $accounts->has($to);
        $moves = $from !== $to && [$from, $to] !== [$estimate->fromAccountId, $estimate->toAccountId];

        return $known && $moves ? [$from, $to] : null;
    }

    /**
     * The estimate at the user's figure for the month. One that follows
     * income only takes a zero: its amount is a share of each income.
     */
    private static function figured(TransferEstimate $estimate, ?ForecastTransferAdjustment $adjustment): TransferEstimate
    {
        $amount = $adjustment?->amount;

        if ($amount === null || ($amount > 0 && $estimate->followsIncome())) {
            return $estimate;
        }

        return $estimate->setTo(max($amount, 0));
    }

    /**
     * The pairs with an estimate of their own in the month, either way: the
     * history nets the two, so that estimate already counts what moved
     * between them.
     *
     * @param  list<TransferEstimate>  $estimates
     * @return array<string, true>
     */
    private function pairsCountedIn(array $estimates, string $month): array
    {
        $counted = [];

        foreach ($estimates as $estimate) {
            if ($estimate->month === $month) {
                $counted[self::pair($estimate->fromAccountId, $estimate->toAccountId)] = true;
                $counted[self::pair($estimate->toAccountId, $estimate->fromAccountId)] = true;
            }
        }

        return $counted;
    }

    /**
     * What went from each account to each other one between two days, as
     * the estimator reads the history.
     *
     * @return array<string, int> By pair.
     */
    private function movedSince(string $from, string $to, User $user, string $spaceId): array
    {
        $transactions = $this->history->estimableTransactions($user, $spaceId, $from, $to);
        $legs = $this->pairer->pair($transactions);
        $moved = [];

        foreach ($transactions as $transaction) {
            $destination = ($legs[$transaction->id] ?? null)?->counterpartAccountId;

            if ($transaction->amount < 0 && $destination !== null) {
                $pair = self::pair($transaction->account_id, $destination);
                $moved[$pair] = ($moved[$pair] ?? 0) - $transaction->amount;
            }
        }

        return $moved;
    }

    private static function pair(string $fromAccountId, string $toAccountId): string
    {
        return $fromAccountId.'|'.$toAccountId;
    }
}
