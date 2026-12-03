<?php

use App\Enums\AccountType;
use App\Enums\ForecastFrequency;
use App\Features\Forecast;
use App\Models\Account;
use App\Models\ForecastItem;
use App\Models\ForecastMatch;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Forecast\Data\MonthlyEstimate;
use App\Services\Forecast\Data\Occurrence;
use App\Services\Forecast\ForecastPlanBuilder;
use App\Services\Forecast\ForecastSnapshotService;
use App\Services\Forecast\Refresh\RematchRecentTransactions;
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
    $account = Account::factory()->create(['user_id' => $user->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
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

it('freezes the owner\'s month, not the server\'s', function (string $timezone, string $now, string $month) {
    $user = User::factory()->create(['currency_code' => 'EUR', 'timezone' => $timezone]);
    Account::factory()->create(['user_id' => $user->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR']);

    $this->travelTo(Carbon::parse($now, 'UTC'));

    expect(app(ForecastSnapshotService::class)->freezeCurrentMonth($user)->first()->month->toDateString())->toBe($month);
})->with([
    // The server is already in November.
    'still October west of UTC' => ['America/Argentina/Buenos_Aires', '2026-11-01 00:30:00', '2026-10-01'],
    // The server is still in October.
    'already November east of UTC' => ['Asia/Tokyo', '2026-10-31 16:00:00', '2026-11-01'],
]);

it('rematches the last 45 days of the owner\'s calendar, not the server\'s', function (string $timezone, string $now, string $paidOn, bool $rematched) {
    $user = User::factory()->create(['currency_code' => 'EUR', 'timezone' => $timezone]);
    $account = Account::factory()->create(['user_id' => $user->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    Feature::for($user)->activate(Forecast::class);
    ForecastItem::factory()->amount(-90000)->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'anchor_date' => '2026-01-'.substr($paidOn, -2),
        'date_window_days' => 3,
        'amount_tolerance' => 500,
    ]);
    $payment = Transaction::withoutEvents(fn () => forecastCharge($account, $paidOn, -90000, 'ALQUILER'));

    $this->travelTo(Carbon::parse($now, 'UTC'));
    app(RematchRecentTransactions::class)->run($user);

    expect(ForecastMatch::query()->where('transaction_id', $payment->id)->exists())->toBe($rematched);
})->with([
    // 9 November in Honolulu, 10 November on the server: the owner's window
    // still reaches 25 September.
    'a day further back west of UTC' => ['Pacific/Honolulu', '2026-11-10 05:00:00', '2026-09-25', true],
    // 11 November in Auckland, 10 November on the server: the owner's window
    // no longer reaches 26 September.
    'a day less east of UTC' => ['Pacific/Auckland', '2026-11-10 12:00:00', '2026-09-26', false],
]);

it('estimates income from the three complete months before the owner\'s today (sync adaptation)', function (string $timezone, string $now, int $december) {
    $user = User::factory()->create(['currency_code' => 'EUR', 'timezone' => $timezone]);
    $account = Account::factory()->create(['user_id' => $user->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    $salary = forecastIncomeCategory($user);
    // The account's history starts in June, so July to October all count.
    forecastCharge($account, '2026-06-05', -1000, 'CAFE');
    foreach (['2026-09-28', '2026-10-28'] as $date) {
        forecastCharge($account, $date, 300000, 'NOMINA', $salary);
    }

    $this->travelTo(Carbon::parse($now, 'UTC'));

    $estimates = app(ForecastPlanBuilder::class)->build($user, $user->current_space_id)->input->estimates;
    $income = collect($estimates)->filter(fn (MonthlyEstimate $estimate): bool => $estimate->isIncome() && $estimate->month === '2026-12');

    expect($income->sum('amount'))->toBe($december);
})->with([
    // Still 31 October for the owner: July, August and September count, and
    // only September has the salary, so its median is nothing.
    'still October west of UTC' => ['America/Argentina/Buenos_Aires', '2026-11-01 00:30:00', 0],
    // Already 1 November for the owner: August, September and October count.
    'already November east of UTC' => ['Asia/Tokyo', '2026-10-31 16:00:00', 300000],
]);

it('lands a weekly line on the owner\'s calendar: every 7 days from its date, the first ones from the owner\'s today (sync adaptation)', function (string $timezone, string $now, string $today, array $dates) {
    $user = User::factory()->create(['currency_code' => 'EUR', 'timezone' => $timezone]);
    $account = Account::factory()->create(['user_id' => $user->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    // A Monday cleaner, paid out of the app every week since 23 November.
    ForecastItem::factory()->frequency(ForecastFrequency::Weekly)->amount(-5000)->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'destination_external' => true,
        'anchor_date' => '2026-11-23',
    ]);

    $this->travelTo(Carbon::parse($now, 'UTC'));

    $input = app(ForecastPlanBuilder::class)->build($user, $user->current_space_id)->input;

    expect($input->startDate)->toBe($today)
        ->and(array_slice(array_map(fn (Occurrence $occurrence): string => $occurrence->date, $input->occurrences), 0, 2))->toBe($dates);
})->with([
    // Already Tuesday 1 December in Auckland, still Monday 30 November on the
    // server: Monday's occurrence is gone.
    'east of UTC, just past its midnight' => ['Pacific/Auckland', '2026-11-30 11:30:00', '2026-12-01', ['2026-12-07', '2026-12-14']],
    // Still Monday 30 November in Auckland: it is today's.
    'east of UTC, just before its midnight' => ['Pacific/Auckland', '2026-11-30 10:30:00', '2026-11-30', ['2026-11-30', '2026-12-07']],
    // Still Monday 30 November in Los Angeles, already Tuesday on the server.
    'west of UTC, just before its midnight' => ['America/Los_Angeles', '2026-12-01 07:30:00', '2026-11-30', ['2026-11-30', '2026-12-07']],
    'west of UTC, just past its midnight' => ['America/Los_Angeles', '2026-12-01 08:30:00', '2026-12-01', ['2026-12-07', '2026-12-14']],
]);
