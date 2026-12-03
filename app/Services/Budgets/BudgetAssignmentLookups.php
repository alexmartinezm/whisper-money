<?php

namespace App\Services\Budgets;

use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\BudgetTransaction;
use App\Models\Transaction;
use App\Services\CategoryTree;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;

/**
 * What assigning transactions to budgets reads over and over. Each user's
 * category tree is read once per batch instead of once per transaction.
 *
 * The budget periods and catch-all claimants are read inside the row locks of
 * the transactions they serve, because the assignment deletes the snapshots of
 * every period they leave out: a period or tracking change made by another job
 * while the batch runs must not be read stale and have its fresh snapshots
 * deleted. A batch locks all its rows in one database transaction, so
 * {@see self::readChunk()} reads them once for the batch, under those locks;
 * anything not read that way is queried per transaction.
 *
 * One instance lives for one batch only, so the next batch sees any category
 * re-parented in the meantime.
 */
class BudgetAssignmentLookups
{
    /** @var array<string, array<string, ?string>> */
    private array $parentMaps = [];

    /**
     * The periods of each owner's live budgets overlapping the chunk's dates,
     * keyed by {@see self::ownerKey()}, as {@see self::readChunk()} read them.
     *
     * @var array<string, Collection<int, BudgetPeriod>>
     */
    private array $chunkPeriods = [];

    /** @var array<string, true> the ids of the transactions {@see self::readChunk()} was given */
    private array $chunkTransactionIds = [];

    /**
     * The archived budgets holding a row of each of the chunk's transactions,
     * keyed by transaction id, read on first use.
     *
     * @var array<array-key, Collection<int, Budget>>|null
     */
    private ?array $archivedHolders = null;

    public function __construct(private readonly CategoryTree $tree) {}

    /**
     * {@see CategoryTree::expand()} over the user's tree as this batch read it.
     *
     * @param  array<int, string>  $categoryIds
     * @return array<int, string>
     */
    public function expand(string $userId, array $categoryIds, ?string $spaceId): array
    {
        if (array_filter($categoryIds) === []) {
            return [];
        }

        $parentMap = $this->parentMaps[$userId.'|'.$spaceId] ??= $this->tree->parentMap($userId, $spaceId);

        return $this->tree->expand($userId, $categoryIds, $spaceId, $parentMap);
    }

    /**
     * Read, for a chunk of transactions whose rows the caller has just locked
     * in the database transaction it assigns them in, the periods of each
     * owner's live budgets overlapping the chunk's dates, so
     * {@see self::periodsCovering()} and {@see self::catchAllClaimants()}
     * narrow them down per transaction in memory instead of querying for each.
     * Replaces whatever an earlier call read, so a deadlock retry reads afresh.
     *
     * @param  Collection<int, Transaction>  $transactions  the locked rows
     */
    public function readChunk(Collection $transactions): void
    {
        $this->archivedHolders = null;
        $this->chunkTransactionIds = array_fill_keys($transactions->modelKeys(), true);
        $this->chunkPeriods = $transactions
            ->groupBy(fn (Transaction $transaction): string => $this->ownerKey($transaction->user_id, $transaction->space_id))
            ->map(function (SupportCollection $owned): Collection {
                $first = $owned->first();
                $dates = $owned->pluck('transaction_date');

                return $this->livePeriods($first->user_id, $first->space_id)
                    ->overlapping($dates->min(), $dates->max())
                    ->get();
            })
            ->all();
    }

    /**
     * The periods of the owner's live budgets in the transaction's space that
     * cover its date, with each budget's categories and labels loaded.
     *
     * @return Collection<int, BudgetPeriod>
     */
    public function periodsCovering(Transaction $transaction): Collection
    {
        $periods = $this->chunkPeriodsOf($transaction, $transaction->user_id, $transaction->space_id);

        if ($periods === null) {
            return $this->livePeriods($transaction->user_id, $transaction->space_id)
                ->covering($transaction->transaction_date)
                ->get();
        }

        // Compared as plain `Y-m-d` strings, as BudgetPeriod::scopeOverlapping() does in SQL.
        $day = $transaction->transaction_date->toDateString();

        return $periods
            ->filter(fn (BudgetPeriod $period): bool => $period->start_date->toDateString() <= $day
                && $period->end_date->toDateString() >= $day)
            ->values();
    }

    /**
     * The budgets that take a transaction away from a catch-all as it is being
     * assigned on its own: the live ones sharing its owner and space with a
     * period covering the transaction's date, and the archived ones still
     * holding the transaction. Each comes with its categories and labels loaded.
     *
     * A closed period counts here because the same assignment writes to it, see
     * {@see self::periodsCovering()}: the budget is about to hold what it claims.
     * A backfill writes one period only, so it reads
     * {@see self::runningClaimants()} and the rows other budgets hold instead.
     *
     * Judged by the transaction's date and not by whether a budget overlaps the
     * catch-all period, as upstream does: only a budget that can actually take
     * this transaction displaces the catch-all. A budget created later, or one
     * whose periods stop short, would otherwise drop the expense out of every
     * budget there is.
     *
     * An archived budget stopped taking anything in but keeps what it counted,
     * so it claims exactly that: anything else it used to track is the
     * catch-all's, and what it holds must not be counted a second time.
     *
     * @return Collection<int, Budget>
     */
    public function catchAllClaimants(Budget $catchAll, Transaction $transaction): Collection
    {
        if ($this->chunkPeriodsOf($transaction, $catchAll->user_id, $catchAll->space_id) !== null) {
            return $this->chunkClaimants($catchAll, $transaction);
        }

        $date = $transaction->transaction_date->toDateString();

        return $this->otherBudgets($catchAll)
            ->where(fn (Builder $claimants) => $claimants
                ->where(fn (Builder $live) => $live
                    ->whereNull('archived_at')
                    ->whereHas('periods', fn ($query) => $query
                        ->where('start_date', '<=', $date)
                        ->where('end_date', '>=', $date)))
                ->orWhere(fn (Builder $archived) => $archived
                    ->whereNotNull('archived_at')
                    ->whereHas('periods.budgetTransactions', fn ($query) => $query
                        ->where('transaction_id', $transaction->id))))
            ->get();
    }

    /**
     * The live budgets with a period still running that covers the
     * transaction's date. Only those can be expected to hold what they track
     * today: a closed period keeps the rows of the tracking it ran on, so it
     * claims what it holds and nothing else.
     *
     * @return Collection<int, Budget>
     */
    public function runningClaimants(Budget $catchAll, Transaction $transaction): Collection
    {
        $date = $transaction->transaction_date->toDateString();

        return $this->otherBudgets($catchAll)
            ->whereNull('archived_at')
            ->whereHas('periods', fn ($query) => $query
                ->where('start_date', '<=', $date)
                ->where('end_date', '>=', $date)
                ->where('end_date', '>=', $catchAll->ownerToday()->toDateString()))
            ->get();
    }

    /**
     * The rows other budgets hold for each transaction, whatever those budgets
     * track today, with each row's period and budget loaded. Deleted budgets
     * count nothing any more, so they are left out.
     *
     * @param  array<int, string>  $transactionIds
     * @return array<array-key, Collection<int, BudgetTransaction>> keyed by transaction id
     */
    public function rowsHeldElsewhere(Budget $catchAll, array $transactionIds): array
    {
        return BudgetTransaction::query()
            ->whereIn('transaction_id', $transactionIds)
            ->whereHas('budgetPeriod.budget', fn ($query) => $query
                ->where('user_id', $catchAll->user_id)
                ->where('space_id', $catchAll->space_id)
                ->where('is_catch_all', false))
            ->with(['budgetPeriod.budget.categories:id', 'budgetPeriod.budget.labels:id', 'budgetPeriod.budget.user:id,timezone'])
            ->get()
            ->groupBy('transaction_id')
            ->all();
    }

    /**
     * {@see self::catchAllClaimants()} from what {@see self::readChunk()} read:
     * the budgets of the live periods covering the transaction's date, and the
     * archived ones holding a row of it.
     *
     * @return Collection<int, Budget>
     */
    private function chunkClaimants(Budget $catchAll, Transaction $transaction): Collection
    {
        $live = $this->periodsCovering($transaction)
            ->map(fn (BudgetPeriod $period): Budget => $period->budget)
            ->reject(fn (Budget $budget): bool => $budget->is_catch_all);

        $archived = ($this->archivedHolders()[$transaction->id] ?? new Collection)
            ->filter(fn (Budget $budget): bool => $budget->user_id === $catchAll->user_id && $budget->space_id === $catchAll->space_id);

        return (new Collection([...$live->all(), ...$archived->all()]))->unique('id')->values();
    }

    /**
     * The archived budgets, other than catch-alls, holding a row of each of the
     * chunk's transactions, with their categories and labels loaded. The
     * assignment never writes or deletes an archived budget's rows, so reading
     * them once for the chunk sees what reading them per transaction would.
     *
     * @return array<array-key, Collection<int, Budget>> keyed by transaction id
     */
    private function archivedHolders(): array
    {
        return $this->archivedHolders ??= BudgetTransaction::query()
            ->whereIn('transaction_id', array_keys($this->chunkTransactionIds))
            ->whereHas('budgetPeriod.budget', fn ($query) => $query
                ->whereNotNull('archived_at')
                ->where('is_catch_all', false))
            ->with(['budgetPeriod.budget.categories:id', 'budgetPeriod.budget.labels:id'])
            ->get()
            ->groupBy('transaction_id')
            ->map(fn (SupportCollection $rows): Collection => new Collection(
                $rows->map(fn (BudgetTransaction $row): Budget => $row->budgetPeriod->budget)->unique('id')->values()->all(),
            ))
            ->all();
    }

    /**
     * What {@see self::readChunk()} read for this owner and space, or null when
     * the transaction is not one of the chunk's.
     *
     * @return Collection<int, BudgetPeriod>|null
     */
    private function chunkPeriodsOf(Transaction $transaction, string $userId, ?string $spaceId): ?Collection
    {
        if (! isset($this->chunkTransactionIds[$transaction->id]) || $this->ownerKey($transaction->user_id, $transaction->space_id) !== $this->ownerKey($userId, $spaceId)) {
            return null;
        }

        return $this->chunkPeriods[$this->ownerKey($userId, $spaceId)] ?? null;
    }

    private function ownerKey(string $userId, ?string $spaceId): string
    {
        return $userId.'|'.$spaceId;
    }

    /**
     * The periods of the owner's live budgets in a space, with each budget's
     * categories and labels loaded.
     *
     * @return Builder<BudgetPeriod>
     */
    private function livePeriods(string $userId, ?string $spaceId): Builder
    {
        return BudgetPeriod::query()
            // An archived budget takes in nothing new, whatever the
            // transaction's date; what it already counted stays as it was.
            // Spelled out rather than via Budget::scopeNotArchived: inside
            // a whereHas closure the builder is not typed to the model.
            ->whereHas('budget', fn ($query) => $query
                ->whereNull('archived_at')
                ->where('user_id', $userId)
                ->where('space_id', $spaceId))
            ->with(['budget.categories:id', 'budget.labels:id']);
    }

    /**
     * The budgets, other than catch-alls, sharing a catch-all's owner and space.
     *
     * Dates in the queries built on this are compared as plain strings: a
     * Carbon binding serializes with a time ("Y-m-d H:i:s"), which sorts after a
     * stored date-only end_date on any driver that compares them as strings, so
     * the period's own last day would never match.
     *
     * @return Builder<Budget>
     */
    private function otherBudgets(Budget $catchAll): Builder
    {
        return Budget::query()
            ->where('user_id', $catchAll->user_id)
            ->where('space_id', $catchAll->space_id)
            ->where('is_catch_all', false)
            ->with(['categories:id', 'labels:id']);
    }
}
