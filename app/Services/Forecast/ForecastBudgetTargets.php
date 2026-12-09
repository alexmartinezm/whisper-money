<?php

namespace App\Services\Forecast;

use App\Enums\BudgetPeriodType;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\Category;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The monthly budgets the forecast can stand on: a budget counts for a parent
 * category only when every category it tracks hangs from that parent and it
 * tracks no label, so its limit is about that parent and nothing else. One
 * that mixes parents or follows labels is left out, and the parent falls back
 * to its median. Catch-all and archived budgets never count; several budgets
 * that fit the same parent add up. Amounts are the latest period's regular
 * limit, in the user's currency: the latest period is often one generated
 * ahead, and a one-off amount set on it is about that month alone. That
 * month takes the one-off amount instead (sync adaptation: the fork's
 * one-off budget periods), from one period only.
 */
class ForecastBudgetTargets
{
    /**
     * The largest budget amount the forecast reads, in minor units: the
     * ceiling of its own edits (see ScopesForecastEdits). A budget period
     * takes any amount, and one near the top of an integer would overflow
     * once budgets add up, so a larger one counts as this.
     */
    private const MAX_AMOUNT = 100_000_000_000_000;

    /**
     * Each parent's regular monthly limit and, for the months a period
     * holds a one-off amount, that month's own limit (sync adaptation:
     * upstream's monthlyByParent() gave one limit for every month). A
     * period counts for the month most of its days fall in.
     *
     * @param  array<string, string>  $parents  Each category's top-level ancestor.
     * @return array<string, array{regular: int, months: array<string, int>}> By parent category id; `months` by `Y-m`.
     */
    public function limitsByParent(User $user, string $spaceId, array $parents): array
    {
        $regular = [];
        $oneOff = [];

        $budgets = $this->budgets($user, $spaceId)
            ->where('period_type', BudgetPeriodType::Monthly)
            ->whereDoesntHave('labels')
            ->with(['periods' => fn ($query) => $query->orderByDesc('start_date')])
            ->get();

        foreach ($budgets as $budget) {
            $parent = $this->soleParent($budget, $parents);
            $latest = $budget->periods->first();

            if ($parent === null || $latest === null) {
                continue;
            }

            $limit = min($latest->regularAllocatedAmount(), self::MAX_AMOUNT);

            $regular[$parent] = ($regular[$parent] ?? 0) + $limit;

            foreach ($this->oneOffMonths($budget) as $month => $amount) {
                $oneOff[$parent][$month] = ($oneOff[$parent][$month] ?? 0) + $amount - $limit;
            }
        }

        $limits = [];

        foreach ($regular as $parent => $limit) {
            $limits[$parent] = [
                'regular' => $limit,
                'months' => array_map(fn (int $difference): int => max($limit + $difference, 0), $oneOff[$parent] ?? []),
            ];
        }

        return $limits;
    }

    /**
     * The one-off amount of each month a budget has one for. A month
     * stands on one period only: when two of them are about the same month
     * (a budget that starts mid-month, around a long month), the later one
     * counts, one-off or not.
     *
     * @return array<string, int> By `Y-m` month.
     */
    private function oneOffMonths(Budget $budget): array
    {
        $amounts = [];
        $taken = [];

        // The periods come latest first.
        foreach ($budget->periods as $period) {
            $month = $this->monthOf($period);

            if (! isset($taken[$month]) && $period->hasOneOffAllocation()) {
                $amounts[$month] = min((int) $period->allocated_amount, self::MAX_AMOUNT);
            }

            $taken[$month] = true;
        }

        return $amounts;
    }

    /**
     * The `Y-m` month a period is about: the one its middle day falls in.
     */
    private function monthOf(BudgetPeriod $period): string
    {
        $days = (int) $period->start_date->diffInDays($period->end_date);

        return $period->start_date->copy()->addDays(intdiv($days, 2))->format('Y-m');
    }

    /**
     * The names of the budgets the forecast cannot stand on, because they
     * are not monthly, follow labels or mix parent categories: the review
     * says so, since their categories quietly fall back to the median.
     *
     * @param  array<string, string>  $parents  Each category's top-level ancestor.
     * @return list<string>
     */
    public function unusableNames(User $user, string $spaceId, array $parents): array
    {
        return $this->budgets($user, $spaceId)
            ->withExists('labels')
            ->get()
            ->filter(fn (Budget $budget): bool => $this->usableParent($budget, $parents) === null)
            ->pluck('name')
            ->values()
            ->all();
    }

    /**
     * The live budgets that are not catch-alls, each with its categories.
     *
     * @return Builder<Budget>
     */
    private function budgets(User $user, string $spaceId): Builder
    {
        return Budget::query()
            ->where('user_id', $user->id)
            ->forSpace($spaceId)
            ->notArchived()
            ->where('is_catch_all', false)
            ->with('categories:id');
    }

    /**
     * The parent a monthly budget without labels is about, or null when it is
     * not one the forecast can use.
     *
     * @param  array<string, string>  $parents
     */
    private function usableParent(Budget $budget, array $parents): ?string
    {
        if ($budget->period_type !== BudgetPeriodType::Monthly || (bool) $budget->getAttribute('labels_exists')) {
            return null;
        }

        return $this->soleParent($budget, $parents);
    }

    /**
     * @param  array<string, string>  $parents
     */
    private function soleParent(Budget $budget, array $parents): ?string
    {
        $roots = $budget->categories
            ->map(fn (Category $category): ?string => $parents[$category->id] ?? null)
            ->unique();

        return $roots->count() === 1 ? $roots->first() : null;
    }
}
