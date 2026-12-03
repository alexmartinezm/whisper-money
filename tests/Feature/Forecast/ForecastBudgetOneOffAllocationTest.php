<?php

use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\User;
use App\Services\Forecast\ForecastBudgetTargets;
use App\Services\Forecast\ForecastHistory;

/*
 * The fork generates budget periods ahead of today and lets a single period
 * hold a one-off amount (`regular_allocated_amount` remembers the regular
 * one). The forecast stands on the regular limit, never on a one-off month.
 */

beforeEach(function () {
    $this->user = User::factory()->create(['currency_code' => 'EUR']);
    $this->food = forecastExpenseCategory($this->user);
    $this->groceries = forecastExpenseCategory($this->user, $this->food);
    $this->budget = Budget::factory()->monthly()->create(['user_id' => $this->user->id, 'period_start_day' => 1]);
    $this->budget->categories()->sync([$this->groceries->id]);
    BudgetPeriod::factory()->create(['budget_id' => $this->budget->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-30', 'allocated_amount' => 60000]);

    $this->targets = fn (): array => app(ForecastBudgetTargets::class)->monthlyByParent(
        $this->user,
        $this->user->current_space_id,
        app(ForecastHistory::class)->parentCategories($this->user),
    );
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
