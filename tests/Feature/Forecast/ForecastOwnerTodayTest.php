<?php

use App\Models\Account;
use App\Models\User;
use App\Services\Forecast\ForecastPlanBuilder;
use App\Services\Forecast\SpikeDetector;
use Carbon\Carbon;

/*
 * The server clock is UTC. 2026-11-01 00:30 UTC is still 31 October in Buenos
 * Aires (UTC-3) and 2026-10-31 16:00 UTC is already 1 November in Tokyo
 * (UTC+9): with no date given, the forecast starts on the owner's today and
 * "this month" is the owner's month.
 */

it('starts on the owner\'s today and reads the owner\'s month', function (string $timezone, string $now, string $today, int $spikes) {
    $user = User::factory()->create(['currency_code' => 'EUR', 'timezone' => $timezone]);
    $account = Account::factory()->create(['user_id' => $user->id, 'currency_code' => 'EUR']);
    $groceries = forecastExpenseCategory($user, forecastExpenseCategory($user));
    foreach (['2026-07-10', '2026-08-10', '2026-09-10'] as $date) {
        forecastCharge($account, $date, -10000, 'MERCADONA', $groceries);
    }
    forecastCharge($account, '2026-10-30', -100000, 'EL CORTE INGLES', $groceries);

    $this->travelTo(Carbon::parse($now, 'UTC'));

    // In October the 30 October charge is this month's, and far above the
    // months before it; in November it is part of the baseline.
    expect(app(ForecastPlanBuilder::class)->build($user, $user->current_space_id)->input->startDate)->toBe($today)
        ->and(app(SpikeDetector::class)->detect($user, $user->current_space_id))->toHaveCount($spikes);
})->with([
    'still October west of UTC' => ['America/Argentina/Buenos_Aires', '2026-11-01 00:30:00', '2026-10-31', 1],
    'already November east of UTC' => ['Asia/Tokyo', '2026-10-31 16:00:00', '2026-11-01', 0],
]);
