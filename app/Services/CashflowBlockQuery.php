<?php

namespace App\Services;

use App\Enums\BudgetExpenseType;
use App\Enums\CashflowBlock;
use App\Enums\CategoryType;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\Transaction;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which block of a cashflow period each transaction belongs to, and which
 * transactions the list shows for a block.
 *
 * - `saved` / `invested`: a transaction in a Savings / Investment category
 *   that is not a set-aside account leg, exactly what the summary adds up as
 *   savings and investments.
 * - `fixed`, `variable`, `general`: an expense-side transaction, by the
 *   expense type of the budgets tracking it, read the way the fork's budgets
 *   read a transaction ({@see BudgetTransactionService}): a label a budget
 *   tracks claims it, otherwise it goes by its category. Fixed wins an overlap
 *   with variable; what no budget tracks is general.
 *
 * The classifier ({@see self::blockOf()}) adds up the figures, and its SQL
 * twin ({@see self::apply()}) filters the list; both share the tracked ids.
 *
 * @phpstan-type TrackedIds array{categories: array<int, string>, labels: array<int, string>}
 */
class CashflowBlockQuery
{
    /**
     * Tracked ids already resolved, keyed by user and period.
     *
     * @var array<string, array<string, TrackedIds>>
     */
    private array $trackedCache = [];

    public function __construct(private CategoryTree $tree) {}

    /**
     * The block $transaction falls in, or null when it is in none (income, a
     * transfer, a set-aside account leg). Needs its `category` and `account`
     * loaded, and its `labels` only when the tracked ids include any label.
     *
     * @param  array<string, TrackedIds>  $trackedByType  as {@see self::trackedIds()} returns it
     */
    public function blockOf(Transaction $transaction, array $trackedByType): ?CashflowBlock
    {
        if ($transaction->isExpenseSide()) {
            return match ($this->expenseTypeOf($transaction, $trackedByType)) {
                BudgetExpenseType::Fixed => CashflowBlock::Fixed,
                BudgetExpenseType::Variable => CashflowBlock::Variable,
                null => CashflowBlock::General,
            };
        }

        if ($transaction->isSetAsideAccountLeg()) {
            return null;
        }

        return match ($transaction->categoryType()) {
            CategoryType::Savings => CashflowBlock::Saved,
            CategoryType::Investment => CashflowBlock::Invested,
            default => null,
        };
    }

    /**
     * What keeps a transaction under the transactions page's cashflow block
     * filter, or null when $filters name no block. {@see self::apply()} lists
     * the rows its SQL puts in the block, and whoever adds that list up or
     * writes it out (the analysis drawer, the CSV export) reads each row
     * through {@see self::blockOf()} again, so it shows exactly what the
     * block's figure counts.
     *
     * @param  array<string, mixed>  $filters  as {@see Transaction::scopeApplyFilters()} takes them
     * @return (Closure(Transaction): bool)|null
     */
    public function blockFilter(array $filters): ?Closure
    {
        if (empty($filters['cashflow_block'])) {
            return null;
        }

        $block = CashflowBlock::from($filters['cashflow_block']);
        $tracked = $this->trackedIds(
            $filters['user_id'],
            PeriodComparator::fromRequest(['from' => $filters['date_from'], 'to' => $filters['date_to']]),
        );

        return fn (Transaction $transaction): bool => $this->blockOf($transaction, $tracked) === $block;
    }

    /**
     * Narrow $query to the transactions in $block over $period, among the
     * rows counting towards totals: the SQL twin of
     * {@see self::blockOf()}.
     *
     * The condition runs as an id subquery, so it composes with any other
     * filter, pagination or bulk update without joining into $query.
     *
     * @param  Builder<Transaction>  $query
     * @return Builder<Transaction>
     */
    public function apply(Builder $query, CashflowBlock $block, string $userId, PeriodComparator $period): Builder
    {
        $rows = $this->ownedInPeriod(Transaction::query(), $userId, $period)
            ->countingTowardsTotals()
            ->select('transactions.id');

        $tracked = $this->trackedIds($userId, $period);
        $fixed = $tracked[BudgetExpenseType::Fixed->value];
        $variable = $tracked[BudgetExpenseType::Variable->value];

        match ($block) {
            CashflowBlock::Saved => $rows->setAsideInto(CategoryType::Savings),
            CashflowBlock::Invested => $rows->setAsideInto(CategoryType::Investment),
            CashflowBlock::Fixed => $this->whereExpenseTrackedBy($rows, $fixed, []),
            CashflowBlock::Variable => $this->whereExpenseTrackedBy($rows, $variable, [$fixed]),
            CashflowBlock::General => $this->whereExpenseTrackedBy($rows, null, [$fixed, $variable]),
        };

        // Wrapped in a derived table, which MySQL materializes, so a bulk
        // update can filter on the same table it writes to. MySQL then probes
        // that set once per outer row, so the outer query repeats the owner and
        // range to read only those rows by index instead of the whole table.
        return $this->ownedInPeriod($query, $userId, $period)
            ->whereIn('transactions.id', DB::query()->fromSub($rows, 'cashflow_block_rows')->select('id'));
    }

    /**
     * Categories (children included) and labels tracked by the user's
     * non-catch-all budgets with a period in the range, by expense type.
     * Catch-all budgets are left out: they track whatever nothing else does,
     * which would leave no general expenses at all.
     *
     * @return array<string, TrackedIds>
     */
    public function trackedIds(string $userId, PeriodComparator $period): array
    {
        return $this->trackedIdsByPeriod($userId, [$period])[0];
    }

    /**
     * {@see self::trackedIds()} for several periods at once, in their order:
     * one read of the budgets and of the category tree serves them all, while
     * each period still gets only the budgets with a period overlapping it.
     *
     * @param  list<PeriodComparator>  $periods
     * @return list<array<string, TrackedIds>>
     */
    public function trackedIdsByPeriod(string $userId, array $periods): array
    {
        $keys = array_map(fn (PeriodComparator $period): string => $userId.'|'.$period->from->toDateString().'|'.$period->to->toDateString(), $periods);
        $missing = array_diff_key(array_combine($keys, $periods), $this->trackedCache);

        if ($missing !== []) {
            $this->trackedCache += $this->resolveTrackedIds($userId, $missing);
        }

        return array_map(fn (string $key): array => $this->trackedCache[$key], $keys);
    }

    /**
     * @param  array<string, PeriodComparator>  $periods  keyed by cache key
     * @return array<string, array<string, TrackedIds>>
     */
    private function resolveTrackedIds(string $userId, array $periods): array
    {
        $overlapping = fn (PeriodComparator $period): Closure => fn (Builder $query) => $query->whereIn(
            'budget_periods.id',
            BudgetPeriod::query()->overlapping($period->from, $period->to)->select('id'),
        );
        $flags = array_map(fn (int $index): string => "overlaps_period_{$index}", array_keys(array_values($periods)));

        // Archived budgets included: they still tracked the periods they had,
        // and archiving one must not turn its past spending into general costs.
        $budgets = Budget::query()
            ->where('user_id', $userId)
            ->where('is_catch_all', false)
            ->where(function (Builder $query) use ($periods, $overlapping): void {
                foreach ($periods as $period) {
                    $query->orWhereHas('periods', $overlapping($period));
                }
            })
            ->withExists(array_combine(
                array_map(fn (string $flag): string => "periods as {$flag}", $flags),
                array_map($overlapping, array_values($periods)),
            ))
            ->with('categories:id', 'labels:id')
            ->get();

        // Read once for every type and period instead of once per tree level
        // for each of them; nothing to expand when no budget tracks a category.
        $parentMap = $budgets->contains(fn (Budget $budget): bool => $budget->categories->isNotEmpty())
            ? $this->tree->parentMap($userId)
            : null;

        return array_combine(array_keys($periods), array_map(
            fn (string $flag): array => $budgets
                ->filter(fn (Budget $budget): bool => (bool) $budget->getAttribute($flag))
                ->groupBy(fn (Budget $budget): string => $budget->expense_type->value)
                ->pipe(fn (Collection $byType): array => collect(BudgetExpenseType::cases())
                    ->mapWithKeys(fn (BudgetExpenseType $type): array => [$type->value => $this->trackedBy($userId, $byType->get($type->value, collect()), $parentMap)])
                    ->all()),
            $flags,
        ));
    }

    /**
     * The user's rows dated in the period: with the soft-delete scope's
     * `deleted_at is null`, the leading columns of `idx_transactions_budget_lookup`.
     *
     * @param  Builder<Transaction>  $query
     * @return Builder<Transaction>
     */
    private function ownedInPeriod(Builder $query, string $userId, PeriodComparator $period): Builder
    {
        return $query
            ->where('transactions.user_id', $userId)
            ->whereBetween('transactions.transaction_date', [$period->from, $period->to]);
    }

    /**
     * The expense type of the budgets tracking $transaction, or null when
     * none does. Fixed wins an overlap, so a row is only ever counted once.
     *
     * @param  array<string, TrackedIds>  $trackedByType
     */
    private function expenseTypeOf(Transaction $transaction, array $trackedByType): ?BudgetExpenseType
    {
        foreach ([BudgetExpenseType::Fixed, BudgetExpenseType::Variable] as $type) {
            if ($this->isTrackedBy($transaction, $trackedByType[$type->value])) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Expense-side rows that $trackedBy tracks (any expense-side row when
     * null) and none of $outrankedBy does: the SQL twin of
     * {@see self::blockOf()} for the expense blocks. A row is tracked by a
     * label it carries or by its category.
     *
     * @param  Builder<Transaction>  $rows
     * @param  TrackedIds|null  $trackedBy
     * @param  list<TrackedIds>  $outrankedBy  what the types that win an overlap track
     * @return Builder<Transaction>
     */
    private function whereExpenseTrackedBy(Builder $rows, ?array $trackedBy, array $outrankedBy): Builder
    {
        $rows->expenseSide();

        foreach ($outrankedBy as $tracked) {
            $rows
                ->whereDoesntHave('labels', fn (Builder $labelQuery) => $labelQuery->whereIn('labels.id', $tracked['labels']))
                // Spelled out rather than as a negated whereIn(): an
                // uncategorized row's `category_id IN (...)` is NULL, and
                // negating NULL would drop it instead of keeping it.
                ->where(fn (Builder $category) => $category
                    ->whereNull('transactions.category_id')
                    ->orWhereNotIn('transactions.category_id', $tracked['categories']));
        }

        if ($trackedBy === null) {
            return $rows;
        }

        return $rows->where(fn (Builder $reached) => $reached
            ->whereHas('labels', fn (Builder $labelQuery) => $labelQuery->whereIn('labels.id', $trackedBy['labels']))
            ->orWhereIn('transactions.category_id', $trackedBy['categories']));
    }

    /**
     * Whether $tracked reaches $transaction: its category is tracked, or it
     * carries a tracked label. Needs its `labels` loaded when $tracked has any.
     *
     * @param  TrackedIds  $tracked
     */
    private function isTrackedBy(Transaction $transaction, array $tracked): bool
    {
        return in_array($transaction->category_id, $tracked['categories'], true)
            || ($tracked['labels'] !== [] && $transaction->labels->pluck('id')->intersect($tracked['labels'])->isNotEmpty());
    }

    /**
     * @param  Collection<int, Budget>  $budgets
     * @param  array<string, ?string>|null  $parentMap
     * @return TrackedIds
     */
    private function trackedBy(string $userId, Collection $budgets, ?array $parentMap): array
    {
        return [
            'categories' => $this->tree->expand($userId, $budgets->flatMap(fn (Budget $budget) => $budget->categories->pluck('id'))->all(), parentMap: $parentMap),
            'labels' => $budgets->flatMap(fn (Budget $budget) => $budget->labels->pluck('id'))->unique()->values()->all(),
        ];
    }
}
