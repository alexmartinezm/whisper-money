<?php

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Space;
use App\Models\User;
use App\Services\Forecast\Data\TransferEstimate;
use App\Services\Forecast\ForecastPlanBuilder;
use App\Services\Forecast\ForecastPlanRows;
use Carbon\Carbon;
use Illuminate\Support\Str;

/*
 * The fork's rules on the usual transfers between the user's accounts
 * (sync adaptation): only the user's own movements in the space are read,
 * an account named on the device never reaches a row as ciphertext, and the
 * months come from the owner's today.
 */

function adaptedTransferPlanEstimates(User $user, ?string $startDate = '2026-11-10'): array
{
    return app(ForecastPlanBuilder::class)->build($user, $user->current_space_id, horizonMonths: 3, startDate: $startDate)->transferEstimates;
}

function adaptedMove(Account $from, Account $to, string $date, int $amount): void
{
    forecastCharge($from, $date, -$amount, 'TRASPASO');
    forecastCharge($to, $date, $amount, 'TRASPASO');
}

beforeEach(function () {
    $this->user = User::factory()->create(['currency_code' => 'EUR']);
    $this->checking = Account::factory()->create(['type' => AccountType::Checking, 'name' => 'Daily', 'user_id' => $this->user->id, 'currency_code' => 'EUR']);
});

it('names an account still encrypted on the device as empty in the rows and with a label in the cashflow lines', function () {
    $savings = Account::factory()->create(['type' => AccountType::Savings, 'user_id' => $this->user->id, 'currency_code' => 'EUR']);
    $savings->forceFill(['name' => 'U2FsdGVkX1+cipherSavings==', 'name_iv' => 'iv-savings', 'encrypted' => true])->save();
    foreach (['2026-08-03', '2026-09-03', '2026-10-03'] as $date) {
        adaptedMove($this->checking, $savings, $date, 20000);
    }

    $plan = app(ForecastPlanBuilder::class)->build($this->user, $this->user->current_space_id, horizonMonths: 3, startDate: '2026-11-10');
    $rows = app(ForecastPlanRows::class);
    $one = $rows->build($this->user, $plan, $this->checking, ['2026-11', '2026-12'])['transfers'];
    $all = $rows->buildAll($this->user, $plan, ['2026-11', '2026-12'])['transfers'];

    expect($one)->toHaveCount(1)
        ->and($one[0])->toMatchArray(['direction' => 'out', 'name' => '', 'counterpartyName' => ''])
        ->and($all[0])->toMatchArray(['name' => '', 'counterpartyName' => 'Daily'])
        ->and($plan->occurrenceNames()[$plan->transferEstimates[0]->key()])->toBe('Daily → Encrypted account')
        ->and(json_encode([$one, $all, $plan->occurrenceNames()]))->not->toContain('cipherSavings');
});

it('reads no movement of another user, even the shared space owner\'s, as the other leg', function () {
    $owner = User::factory()->create(['currency_code' => 'EUR']);
    $household = Space::factory()->create(['owner_id' => $owner->id]);
    $household->members()->attach($this->user->id, ['id' => (string) Str::uuid(), 'role' => 'member']);
    $this->user->forceFill(['current_space_id' => $household->id])->save();
    $mine = Account::factory()->create(['type' => AccountType::Checking, 'user_id' => $this->user->id, 'space_id' => $household->id, 'currency_code' => 'EUR']);
    $theirs = Account::factory()->create(['type' => AccountType::Checking, 'user_id' => $owner->id, 'space_id' => $household->id, 'currency_code' => 'EUR']);
    $stranger = Account::factory()->create(['type' => AccountType::Checking, 'currency_code' => 'EUR']);
    foreach (['2026-08-05', '2026-09-05', '2026-10-05'] as $date) {
        adaptedMove($mine, $theirs, $date, 30000);
        adaptedMove($stranger, $mine, $date, 45000);
    }

    expect(adaptedTransferPlanEstimates($this->user->fresh()))->toBeEmpty();
});

it('reads no movement of the user\'s own account in another space as the other leg', function () {
    $other = Space::factory()->create(['owner_id' => $this->user->id]);
    $elsewhere = Account::factory()->create(['type' => AccountType::Savings, 'user_id' => $this->user->id, 'space_id' => $other->id, 'currency_code' => 'EUR']);
    foreach (['2026-08-05', '2026-09-05', '2026-10-05'] as $date) {
        adaptedMove($this->checking, $elsewhere, $date, 30000);
    }

    expect(adaptedTransferPlanEstimates($this->user))->toBeEmpty();
});

it('projects nothing between two accounts the forecast leaves out', function () {
    $loan = Account::factory()->loan()->create(['user_id' => $this->user->id, 'currency_code' => 'EUR']);
    $house = Account::factory()->create(['type' => AccountType::RealEstate, 'user_id' => $this->user->id, 'currency_code' => 'EUR']);
    foreach (['2026-08-05', '2026-09-05', '2026-10-05'] as $date) {
        adaptedMove($house, $loan, $date, 30000);
    }

    expect(adaptedTransferPlanEstimates($this->user))->toBeEmpty();
});

/*
 * The server clock is UTC. 2026-11-01 00:30 UTC is still 31 October in Buenos
 * Aires and 2026-10-31 16:00 UTC is already 1 November in Tokyo. With moves
 * only in September and October, October's window (July to September) has a
 * zero median and November's (August to October) one of 300.
 */
it('takes its three months from the owner\'s today', function (string $timezone, string $now, array $expected) {
    $this->user->forceFill(['timezone' => $timezone])->save();
    $savings = Account::factory()->create(['type' => AccountType::Savings, 'user_id' => $this->user->id, 'currency_code' => 'EUR']);
    forecastCharge($this->checking, '2026-07-02', -1000, 'CAFE');
    forecastCharge($savings, '2026-07-31', 500, 'INTERESES');
    adaptedMove($this->checking, $savings, '2026-09-05', 30000);
    adaptedMove($this->checking, $savings, '2026-10-05', 30000);

    $this->travelTo(Carbon::parse($now, 'UTC'));

    $estimates = adaptedTransferPlanEstimates($this->user->fresh(), null);

    expect(array_map(fn (TransferEstimate $estimate): array => [$estimate->month, $estimate->amount], $estimates))->toBe($expected);
})->with([
    'still October west of UTC' => ['America/Argentina/Buenos_Aires', '2026-11-01 00:30:00', []],
    'already November east of UTC' => ['Asia/Tokyo', '2026-10-31 16:00:00', [['2026-11', 30000], ['2026-12', 30000], ['2027-01', 30000]]],
]);
