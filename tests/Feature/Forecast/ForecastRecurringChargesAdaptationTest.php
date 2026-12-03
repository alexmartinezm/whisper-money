<?php

use App\Enums\AccountType;
use App\Features\Forecast;
use App\Features\RecurringChargesInTransactions;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\ForecastEstimateAdjustment;
use App\Models\ForecastRecurringDrop;
use App\Models\User;
use App\Services\Forecast\Data\RecurringCharge;
use App\Services\Forecast\RecurringCharges;
use Inertia\Testing\AssertableInertia;
use Laravel\Pennant\Feature;

/*
 * The "Recurring transactions" card, and the Transactions page's "Recurring
 * charges" panel that reads the same payload, on this fork (sync
 * adaptation): what they show and the key a charge is named by never come
 * from a field still encrypted on the owner's device, and "next month",
 * where a drop starts, and "today", which tells a late charge, are the
 * owner's.
 */

/**
 * A checking account of `$user` paying a gym 45.00 on the 2nd of every month
 * from May to November 2026, with `$attributes` on every charge.
 *
 * @param  array<string, mixed>  $account
 * @param  array<string, mixed>  $attributes
 */
function recurringAdaptationGym(User $user, array $account = [], array $attributes = []): Account
{
    $checking = Account::factory()->create(['user_id' => $user->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR', 'name' => 'Checking', ...$account]);
    AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-11-01', 'balance' => 500000]);
    $sport = forecastExpenseCategory($user, name: 'Sport');

    foreach (['2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11'] as $month) {
        forecastCharge($checking, "{$month}-02", -4500, 'GYM', $sport, ['creditor_name' => 'Basic Fit', ...$attributes]);
    }

    return $checking;
}

it('shows and keys a charge whose descriptions and account name are encrypted without any ciphertext', function () {
    $this->travelTo('2026-11-26 12:00:00');
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    Feature::for($user)->activate(Forecast::class);
    $checking = recurringAdaptationGym(
        $user,
        ['name' => 'U2FsdGVkX1+cipherAccount==', 'name_iv' => 'iv-account'],
        ['description' => 'U2FsdGVkX1+cipherGym==', 'description_iv' => 'iv-gym', 'creditor_name' => null],
    );

    $charge = collect(app(RecurringCharges::class)->for($user, $user->current_space_id))->sole();

    expect($charge->name)->toBe('')
        ->and($charge->key)->toBe(RecurringCharge::keyOf($checking->id, "~{$checking->id}:out:2"));

    $this->actingAs($user)->get(route('forecast.index'))->assertInertia(fn (AssertableInertia $page) => $page
        ->loadDeferredProps('recurring-charges', function (AssertableInertia $reload) {
            $reload->where('recurringCharges.charges.0.name', '')
                ->where('recurringCharges.charges.0.accountName', '');

            expect(json_encode($reload->toArray()['props']['recurringCharges']))->not->toContain('cipher');
        }));

    $this->actingAs($user)->post(route('forecast.recurring-charges.drops.store'), ['key' => $charge->key])->assertSessionHasNoErrors();

    expect(json_encode(ForecastRecurringDrop::query()->sole()->getAttributes()))->not->toContain('cipher');
});

it('starts a drop on the month after the owner\'s today, at a moment when UTC is in another month', function (string $timezone, string $now, string $startsOn) {
    $this->travelTo($now);
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'timezone' => $timezone]);
    Feature::for($user)->activate(Forecast::class);
    recurringAdaptationGym($user);
    $gym = collect(app(RecurringCharges::class)->for($user, $user->current_space_id))->sole();

    $this->actingAs($user)->post(route('forecast.recurring-charges.drops.store'), ['key' => $gym->key])->assertSessionHasNoErrors();

    expect(ForecastEstimateAdjustment::query()->sole()->starts_on->toDateString())->toBe($startsOn);
})->with([
    'Auckland, already 1 December there' => ['Pacific/Auckland', '2026-11-30 11:30:00', '2027-01-01'],
    'Los Angeles, still 30 November there' => ['America/Los_Angeles', '2026-12-01 07:30:00', '2026-12-01'],
]);

it('sends the Transactions page panel no ciphertext either', function () {
    $this->travelTo('2026-11-26 12:00:00');
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    Feature::for($user)->activate([Forecast::class, RecurringChargesInTransactions::class]);
    recurringAdaptationGym(
        $user,
        ['name' => 'U2FsdGVkX1+cipherAccount==', 'name_iv' => 'iv-account'],
        ['description' => 'U2FsdGVkX1+cipherGym==', 'description_iv' => 'iv-gym', 'creditor_name' => null],
    );

    $this->actingAs($user)->get(route('transactions.index'))->assertInertia(fn (AssertableInertia $page) => $page
        ->loadDeferredProps('recurring-charges', function (AssertableInertia $reload) {
            $reload->where('recurringCharges.charges.0.name', '')
                ->where('recurringCharges.charges.0.accountName', '');

            expect(json_encode($reload->toArray()['props']['recurringCharges']))->not->toContain('cipher');
        }));
});

it('sends the panel the owner\'s today, which tells a late charge, at a moment when UTC is on another day', function (string $timezone, string $now, string $today) {
    $this->travelTo($now);
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'timezone' => $timezone]);
    Feature::for($user)->activate([Forecast::class, RecurringChargesInTransactions::class]);
    recurringAdaptationGym($user);

    $this->actingAs($user)->get(route('transactions.index'))->assertInertia(fn (AssertableInertia $page) => $page
        ->loadDeferredProps('recurring-charges', fn (AssertableInertia $reload) => $reload
            ->where('recurringCharges.today', $today)
            ->where('recurringCharges.charges.0.nextChargeOn', '2026-12-02')));
})->with([
    // Late for the owner, not yet for UTC.
    'Auckland, already 3 December there' => ['Pacific/Auckland', '2026-12-02 11:30:00', '2026-12-03'],
    // Not late for the owner, already for UTC.
    'Los Angeles, still 2 December there' => ['America/Los_Angeles', '2026-12-03 07:30:00', '2026-12-02'],
]);
