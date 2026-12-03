<?php

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\ForecastAccountSetting;
use App\Models\User;
use App\Services\Forecast\ForecastBalanceTrends;
use App\Services\Forecast\ForecastPlanBuilder;
use App\Services\Forecast\ForecastProjector;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;

/*
 * The balance trend over the fork's BalanceLookup (sync adaptation), which
 * only carries a recorded balance forward: a month end counts once a balance
 * is on file on or before it, and never before the first one. Starting on
 * 26 Nov 2026, the month ends read are those of Nov 2025 to Oct 2026.
 */

beforeEach(function () {
    $this->user = User::factory()->create(['currency_code' => 'EUR']);
});

/**
 * @param  array<string, int>  $balances  By date.
 */
function fewBalancesAccount(User $user, array $balances): Account
{
    $account = Account::factory()->create(['user_id' => $user->id, 'type' => AccountType::Investment, 'currency_code' => 'EUR']);

    foreach ($balances as $date => $balance) {
        AccountBalance::factory()->create(['account_id' => $account->id, 'balance_date' => $date, 'balance' => $balance]);
    }

    return $account;
}

it('draws the trend of an account with few balances from the month ends they cover', function (array $balances, ?array $trend) {
    $account = fewBalancesAccount($this->user, $balances);

    $trends = app(ForecastBalanceTrends::class)->for(new Collection([$account]), '2026-11-26');

    expect(isset($trends[$account->id]) ? $trends[$account->id]->toArray() : null)->toBe($trend);
})->with([
    'no balance: no trend' => [[], null],
    'one balance this month: no month end yet, no trend' => [['2026-11-20' => 500_000], null],
    'one balance last month: one month end, kept flat' => [['2026-10-10' => 500_000], ['monthly' => null, 'band' => null, 'points' => 1]],
    'two balances: kept flat' => [['2026-09-30' => 500_000, '2026-10-31' => 520_000], ['monthly' => null, 'band' => null, 'points' => 2]],
    'balances only in the last four months: a line through them' => [
        ['2026-07-31' => 500_000, '2026-08-31' => 510_000, '2026-09-30' => 520_000, '2026-10-31' => 530_000],
        ['monthly' => 10_000, 'band' => 0, 'points' => 4],
    ],
    'one balance from before the year, carried to every month end: a level line' => [['2025-06-30' => 500_000], ['monthly' => 0, 'band' => 0, 'points' => 12]],
]);

it('never reads a month end before the first balance through older movements', function () {
    $account = fewBalancesAccount($this->user, ['2026-08-31' => 500_000, '2026-09-30' => 520_000, '2026-10-31' => 540_000]);
    foreach (['2026-03-10', '2026-04-10', '2026-05-10', '2026-06-10', '2026-07-10'] as $date) {
        forecastCharge($account, $date, 20_000, 'APORTACION');
    }

    $trends = app(ForecastBalanceTrends::class)->for(new Collection([$account]), '2026-11-26');

    expect($trends[$account->id]->toArray())->toBe(['monthly' => null, 'band' => null, 'points' => 3]);
});

it('lets a level line replace the yearly rate, and a kept-flat account keep it', function (array $balances, ?int $slope, int $growth) {
    $account = fewBalancesAccount($this->user, $balances);
    ForecastAccountSetting::factory()->create(['account_id' => $account->id, 'annual_rate_bps' => 1200]);

    $plan = app(ForecastPlanBuilder::class)->build($this->user, $this->user->current_space_id, horizonMonths: 3, startDate: '2026-11-26');

    expect($plan->input->accounts[0]->trendSlope)->toBe($slope)
        ->and(app(ForecastProjector::class)->project($plan->input)['accounts'][0]['months'][1]['growth'])->toBe($growth);
})->with([
    'one old balance: the level line wins, no growth' => [['2025-06-30' => 500_000], 0, 0],
    'two balances: the 12 % rate on the close' => [['2026-09-30' => 500_000, '2026-10-31' => 500_000], null, 5_000],
]);

/*
 * The server clock is UTC. 2026-11-01 00:30 UTC is still 31 October in Buenos
 * Aires, whose month ends run to September (three with a balance), and
 * 2026-10-31 16:00 UTC is already 1 November in Tokyo, whose run to October
 * (four).
 */
it('reads the month ends from the owner\'s today', function (string $timezone, string $now, array $trend) {
    $this->user->forceFill(['timezone' => $timezone])->save();
    $account = fewBalancesAccount($this->user, ['2026-07-31' => 500_000, '2026-08-31' => 510_000, '2026-09-30' => 520_000, '2026-10-31' => 530_000]);

    $this->travelTo(Carbon::parse($now, 'UTC'));

    expect(app(ForecastPlanBuilder::class)->build($this->user->fresh(), $this->user->current_space_id, horizonMonths: 3)->trends[$account->id]->toArray())->toBe($trend);
})->with([
    'still October west of UTC' => ['America/Argentina/Buenos_Aires', '2026-11-01 00:30:00', ['monthly' => null, 'band' => null, 'points' => 3]],
    'already November east of UTC' => ['Asia/Tokyo', '2026-10-31 16:00:00', ['monthly' => 10_000, 'band' => 0, 'points' => 4]],
]);
