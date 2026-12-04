<?php

use App\Enums\ForecastSuggestionKind;
use App\Features\Forecast;
use App\Mcp\Servers\WhisperMoneyServer;
use App\Mcp\Tools\GetForecast;
use App\Models\Account;
use App\Models\ForecastDismissal;
use App\Models\ForecastEstimateAdjustment;
use App\Models\ForecastRecurringDrop;
use App\Models\User;
use App\Services\Forecast\Data\CategoryEstimate;
use App\Services\Forecast\Data\ForecastCandidate;
use App\Services\Forecast\Data\RecurringCharge;
use App\Services\Forecast\ForecastPlanBuilder;
use App\Services\Forecast\ForecastSuggestions;
use App\Services\Forecast\RecurringCharges;
use Laravel\Pennant\Feature;

/*
 * Upstream #1458 takes "I'm dropping it" and "Keep" away from the recurring
 * charges, and the answers users gave before stay stored: a drop's row in
 * forecast_recurring_drops with the estimate adjustment it lowered, and a
 * keep's ForecastDismissal of kind Kept. Neither record feeds the forecast,
 * before or after the change: the adjustment alone lowers the plan, like one
 * set by hand, and a kept charge changes nothing. So the figures stay the
 * ones the forecast showed before (sync adaptation: upstream only pins the
 * Leisure row of next month).
 *
 * On 26 Nov 2026, over recurringChargesHistory(): Netflix (15.99 a month in
 * Leisure) was dropped from December, which lowered Leisure from 59.99 to
 * 44.00 a month; Basic Fit was kept.
 */
beforeEach(function () {
    $this->travelTo('2026-11-26 12:00:00');

    $this->user = User::factory()->onboarded()->subscribed()->create(['currency_code' => 'EUR', 'paywall_seen_at' => now()]);
    Feature::for($this->user)->activate(Forecast::class);
    [$this->checking, $this->leisure] = recurringChargesHistory($this->user);

    $charges = collect(app(RecurringCharges::class)->for($this->user, $this->user->current_space_id))
        ->keyBy(fn (RecurringCharge $charge): string => $charge->name);
    $adjustment = ForecastEstimateAdjustment::factory()->create([
        'user_id' => $this->user->id, 'account_id' => $this->checking->id, 'category_id' => $this->leisure->id,
        'starts_on' => '2026-12-01', 'ends_on' => null, 'amount' => 4400,
    ]);
    $this->drop = ForecastRecurringDrop::factory()->create([
        'user_id' => $this->user->id, 'forecast_estimate_adjustment_id' => $adjustment->id,
        'charge_key' => $charges['Netflix']->key, 'reduction' => 1599, 'adjustment_amount' => 4400, 'created_adjustment' => true,
    ]);
    $this->kept = ForecastDismissal::factory()->create([
        'user_id' => $this->user->id, 'fingerprint' => $charges['Basic Fit']->key, 'kind' => ForecastSuggestionKind::Kept,
    ]);
});

/**
 * What the forecast works out for the user: the plan's category estimates
 * on their checking account, the yearly payments it proposes, and what
 * get_forecast answers.
 *
 * @return array{estimates: list<array<string, mixed>>, suggestions: list<array<int, mixed>>, mcp: array<string, mixed>}
 */
function pastRecurringAnswersFigures(User $user, Account $checking): array
{
    $plan = app(ForecastPlanBuilder::class)->build($user, $user->current_space_id, [$checking->id], 3);
    $response = WhisperMoneyServer::actingAs($user)->tool(GetForecast::class, [])->assertOk()->assertHasNoErrors();

    return [
        'estimates' => array_map(fn (CategoryEstimate $estimate): array => [
            $estimate->categoryId, $estimate->month, $estimate->kind->value, $estimate->amount, $estimate->planned, $estimate->basis->value,
        ], $plan->categoryEstimates),
        'suggestions' => array_map(fn (ForecastCandidate $candidate): array => [
            $candidate->kind->value, $candidate->accountId, $candidate->identity(), $candidate->amount,
        ], app(ForecastSuggestions::class)->for($user, $user->current_space_id)),
        'mcp' => json_decode((string) (fn () => $this->response->toArray()['result']['content'][0]['text'])->call($response), true),
    ];
}

/**
 * get_forecast's `estimated_expenses` of the checking account, by month.
 *
 * @param  array<string, mixed>  $mcp
 * @return array<string, int>
 */
function pastRecurringAnswersEstimatedExpenses(array $mcp, Account $checking): array
{
    $account = collect($mcp['accounts'])->firstOrFail(fn (array $account): bool => $account['id'] === $checking->id);

    return collect($account['months'])->mapWithKeys(fn (array $month): array => [$month['month'] => $month['estimated_expenses']])->all();
}

it('works out the same plan, suggestions and get_forecast with or without the records a past drop and keep left', function () {
    $with = pastRecurringAnswersFigures($this->user, $this->checking);

    $this->drop->delete();
    $this->kept->delete();

    expect(ForecastEstimateAdjustment::query()->count())->toBe(1)
        ->and(pastRecurringAnswersFigures($this->user, $this->checking))->toBe($with);
});

it('keeps taking what the drop took off next month\'s Leisure through its adjustment, and only from then on', function () {
    $with = pastRecurringAnswersFigures($this->user, $this->checking);
    $leisure = fn (array $figures, string $month): ?int => collect($figures['estimates'])
        ->first(fn (array $row): bool => $row[0] === $this->leisure->id && $row[1] === $month && $row[2] === 'expense')[4] ?? null;

    // Undoing the drop by hand: the adjustment goes, and its drop with it.
    ForecastEstimateAdjustment::query()->sole()->delete();
    $without = pastRecurringAnswersFigures($this->user, $this->checking);
    $estimated = [pastRecurringAnswersEstimatedExpenses($with['mcp'], $this->checking), pastRecurringAnswersEstimatedExpenses($without['mcp'], $this->checking)];

    expect(ForecastRecurringDrop::query()->count())->toBe(0)
        ->and([$leisure($with, '2026-11'), $leisure($with, '2026-12'), $leisure($with, '2027-01')])->toBe([5999, 4400, 4400])
        ->and([$leisure($without, '2026-11'), $leisure($without, '2026-12'), $leisure($without, '2027-01')])->toBe([5999, 5999, 5999])
        ->and($estimated[0]['2026-11'])->toBe($estimated[1]['2026-11'])
        ->and(collect($estimated[1])->except('2026-11')->map(fn (int $amount, string $month): int => $amount - $estimated[0][$month])->unique()->values()->all())->toBe([1599]);
});
