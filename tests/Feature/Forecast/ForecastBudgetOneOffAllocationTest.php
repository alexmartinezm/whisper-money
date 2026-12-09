<?php

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\User;
use App\Services\Forecast\Data\CategoryEstimate;
use App\Services\Forecast\ForecastBudgetTargets;
use App\Services\Forecast\ForecastHistory;
use App\Services\Forecast\ForecastPlanBuilder;
use App\Services\Forecast\ForecastProjector;

/*
 * The fork generates budget periods ahead of today and lets a single period
 * hold a one-off amount (`regular_allocated_amount` remembers the regular
 * one). The forecast stands on the regular limit, and on the one-off amount
 * only in the month that period is about.
 */

beforeEach(function () {
    $this->user = User::factory()->create(['currency_code' => 'EUR']);
    $this->food = forecastExpenseCategory($this->user);
    $this->groceries = forecastExpenseCategory($this->user, $this->food);
    $this->budget = Budget::factory()->monthly()->create(['user_id' => $this->user->id, 'period_start_day' => 1]);
    $this->budget->categories()->sync([$this->groceries->id]);
    BudgetPeriod::factory()->create(['budget_id' => $this->budget->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-30', 'allocated_amount' => 60000]);

    $this->limits = fn (): array => app(ForecastBudgetTargets::class)->limitsByParent(
        $this->user,
        $this->user->current_space_id,
        app(ForecastHistory::class)->parentCategories($this->user),
    );
    $this->targets = fn (): array => array_map(fn (array $limit): int => $limit['regular'], ($this->limits)());
});

it('reads the regular limit of a period generated ahead with a one-off amount', function () {
    BudgetPeriod::factory()->create([
        'budget_id' => $this->budget->id,
        'start_date' => '2026-12-01',
        'end_date' => '2026-12-31',
        'allocated_amount' => 150000,
        'regular_allocated_amount' => 60000,
    ]);

    expect(($this->targets)())->toBe([$this->food->id => 60000]);
});

it('reads a regular limit that changed from the latest period on', function () {
    BudgetPeriod::factory()->create(['budget_id' => $this->budget->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'allocated_amount' => 70000]);

    expect(($this->targets)())->toBe([$this->food->id => 70000]);
});

it('reads a one-off amount for its own month only', function () {
    BudgetPeriod::factory()->create(['budget_id' => $this->budget->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'allocated_amount' => 45000, 'regular_allocated_amount' => 60000]);
    BudgetPeriod::factory()->create(['budget_id' => $this->budget->id, 'start_date' => '2027-01-01', 'end_date' => '2027-01-31', 'allocated_amount' => 60000]);

    expect(($this->limits)())->toBe([$this->food->id => ['regular' => 60000, 'months' => ['2026-12' => 45000]]]);
});

it('has no month of its own for a budget without a one-off amount', function () {
    expect(($this->limits)())->toBe([$this->food->id => ['regular' => 60000, 'months' => []]]);
});

it('adds a one-off month of one budget to the regular limit of another on the same parent', function () {
    $dining = forecastExpenseCategory($this->user, $this->food);
    $other = Budget::factory()->monthly()->create(['user_id' => $this->user->id, 'period_start_day' => 1]);
    $other->categories()->sync([$dining->id]);
    BudgetPeriod::factory()->create(['budget_id' => $other->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'allocated_amount' => 20000]);
    BudgetPeriod::factory()->create(['budget_id' => $this->budget->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'allocated_amount' => 10000, 'regular_allocated_amount' => 60000]);

    expect(($this->limits)())->toBe([$this->food->id => ['regular' => 80000, 'months' => ['2026-12' => 30000]]]);
});

it('counts a period that starts mid-month for the month most of its days fall in', function () {
    BudgetPeriod::factory()->create(['budget_id' => $this->budget->id, 'start_date' => '2026-11-25', 'end_date' => '2026-12-24', 'allocated_amount' => 45000, 'regular_allocated_amount' => 60000]);

    expect(($this->limits)()[$this->food->id]['months'])->toBe(['2026-12' => 45000]);
});

it('stands a month on one period only when two of them are about it: the later one', function () {
    // A budget from the 16th: both periods have their middle day in March.
    BudgetPeriod::factory()->create(['budget_id' => $this->budget->id, 'start_date' => '2027-02-16', 'end_date' => '2027-03-15', 'allocated_amount' => 45000, 'regular_allocated_amount' => 60000]);
    BudgetPeriod::factory()->create(['budget_id' => $this->budget->id, 'start_date' => '2027-03-16', 'end_date' => '2027-04-15', 'allocated_amount' => 40000, 'regular_allocated_amount' => 60000]);

    expect(($this->limits)()[$this->food->id])->toBe(['regular' => 60000, 'months' => ['2027-03' => 40000]]);
});

it('leaves a month on the regular limit when the later of its two periods has no one-off amount', function () {
    BudgetPeriod::factory()->create(['budget_id' => $this->budget->id, 'start_date' => '2027-02-16', 'end_date' => '2027-03-15', 'allocated_amount' => 45000, 'regular_allocated_amount' => 60000]);
    BudgetPeriod::factory()->create(['budget_id' => $this->budget->id, 'start_date' => '2027-03-16', 'end_date' => '2027-04-15', 'allocated_amount' => 60000]);

    expect(($this->limits)()[$this->food->id])->toBe(['regular' => 60000, 'months' => []]);
});

it('reads no budget amount beyond the forecast\'s own ceiling, so budgets that add up never overflow', function () {
    $dining = forecastExpenseCategory($this->user, $this->food);
    $other = Budget::factory()->monthly()->create(['user_id' => $this->user->id, 'period_start_day' => 1]);
    $other->categories()->sync([$dining->id]);
    BudgetPeriod::factory()->create(['budget_id' => $other->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'allocated_amount' => PHP_INT_MAX]);
    BudgetPeriod::factory()->create(['budget_id' => $this->budget->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'allocated_amount' => PHP_INT_MAX, 'regular_allocated_amount' => 60000]);

    $ceiling = 100_000_000_000_000;

    expect(($this->limits)())->toBe([$this->food->id => ['regular' => $ceiling + 60000, 'months' => ['2026-12' => 2 * $ceiling]]]);
});

it('projects the month of a one-off period on its amount, and every other month on the regular one', function () {
    $checking = Account::factory()->create(['user_id' => $this->user->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-12-08', 'balance' => 100000]);
    BudgetPeriod::factory()->create(['budget_id' => $this->budget->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'allocated_amount' => 45000, 'regular_allocated_amount' => 60000]);
    BudgetPeriod::factory()->create(['budget_id' => $this->budget->id, 'start_date' => '2027-01-01', 'end_date' => '2027-01-31', 'allocated_amount' => 60000]);

    foreach (['2026-09-10', '2026-10-10', '2026-11-10'] as $date) {
        forecastCharge($checking, $date, -55000, 'SUPERMARKET', $this->groceries);
    }
    forecastCharge($checking, '2026-12-03', -5000, 'SUPERMARKET', $this->groceries);

    // The start date is given, so the test never reads today's.
    $plan = app(ForecastPlanBuilder::class)->build($this->user, $this->user->current_space_id, horizonMonths: 3, startDate: '2026-12-09');
    $food = collect($plan->categoryEstimates)->filter(fn (CategoryEstimate $estimate): bool => $estimate->categoryId === $this->food->id)->keyBy('month');
    $months = app(ForecastProjector::class)->project($plan->input)['accounts'][0]['months'];

    expect($food['2026-12'])->planned->toBe(45000)->spent->toBe(5000)->amount->toBe(40000)->budgetAmount->toBe(45000)
        ->and($food['2027-01'])->planned->toBe(60000)->amount->toBe(60000)->budgetAmount->toBe(60000)
        ->and($food['2027-02'])->amount->toBe(60000)
        ->and(array_column($months, 'expenses', 'month'))->toBe(['2026-12' => 40000, '2027-01' => 60000, '2027-02' => 60000])
        ->and($months[0]['close'])->toBe(100000 - 40000);
});
