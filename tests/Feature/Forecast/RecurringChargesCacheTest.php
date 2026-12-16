<?php

use App\Enums\AccountType;
use App\Enums\ForecastFrequency;
use App\Enums\TransactionSource;
use App\Features\Forecast;
use App\Models\Account;
use App\Models\Category;
use App\Models\ForecastRecurringKind;
use App\Models\ForecastRecurringView;
use App\Models\User;
use App\Services\Forecast\Data\RecurringCharge;
use App\Services\Forecast\ForecastStartOver;
use App\Services\Forecast\RecurringCharges;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Pennant\Feature;

/**
 * RecurringCharges keeps what it worked out for three days per user and
 * space, over the history recurringChargesHistory() books on 26 Nov 2026:
 * Mapfre (quarterly), Basic Fit and Netflix (monthly). A Spotify charge
 * booked after the first run is what tells a kept answer from a fresh one.
 */
beforeEach(function () {
    $this->travelTo('2026-11-26 12:00:00');

    $this->user = User::factory()->onboarded()->subscribed()->create(['currency_code' => 'EUR', 'paywall_seen_at' => now()]);
    Feature::for($this->user)->activate(Forecast::class);
    [$this->checking, $this->leisure] = recurringChargesHistory($this->user);
    $this->spaceId = $this->user->activeSpace()->id;
});

/**
 * @return list<string>
 */
function recurringChargeNames(User $user, ?string $spaceId = null, ?string $today = null): array
{
    return array_map(fn (RecurringCharge $charge): string => $charge->name, app(RecurringCharges::class)->for($user, $spaceId ?? $user->activeSpace()->id, $today));
}

function bookSpotify(Account $checking, Category $category): void
{
    foreach (['2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11'] as $month) {
        forecastCharge($checking, "{$month}-15", -1099, 'SPOTIFY', $category, ['creditor_name' => 'Spotify']);
    }
}

it('works the charges out once and reads them back without touching the history for three days', function () {
    expect(recurringChargeNames($this->user))->toBe(['Mapfre', 'Basic Fit', 'Netflix']);

    bookSpotify($this->checking, $this->leisure);
    DB::enableQueryLog();

    expect(recurringChargeNames($this->user))->toBe(['Mapfre', 'Basic Fit', 'Netflix']);

    $this->travelTo('2026-11-29 11:59:00');
    expect(recurringChargeNames($this->user))->toBe(['Mapfre', 'Basic Fit', 'Netflix'])
        ->and(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, 'transactions'))->all())->toBe([]);
});

it('works them out again once three days have gone', function () {
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);

    $this->travelTo('2026-11-29 12:01:00');

    expect(recurringChargeNames($this->user))->toContain('Spotify');
});

it('always works them out afresh for a caller that names its own today', function () {
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);

    expect(recurringChargeNames($this->user, today: '2026-11-26'))->toContain('Spotify')
        ->and(recurringChargeNames($this->user))->not->toContain('Spotify');
});

it('keeps each space apart', function () {
    expect(recurringChargeNames($this->user))->toHaveCount(3)
        ->and(recurringChargeNames($this->user, (string) Str::uuid()))->toBe([]);
});

it('reads back the same charges from a store that serializes them', function () {
    config(['cache.default' => 'file']);
    Cache::store('file')->flush();

    $fresh = app(RecurringCharges::class)->for($this->user, $this->spaceId);
    $kept = app(RecurringCharges::class)->for($this->user, $this->spaceId);

    expect(Cache::store('file')->get("forecast:recurring-charges:v1:{$this->user->id}:{$this->spaceId}"))->toBeArray()->toHaveCount(3)
        ->and($kept)->toEqual($fresh)
        ->and($kept[2]->frequency)->toBe(ForecastFrequency::Monthly);

    Cache::store('file')->flush();
});

it('forgets them when the forecast covers an account or stops covering it', function (bool $included) {
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);

    $this->actingAs($this->user)->patch(route('forecast.accounts.update', $this->checking), ['included' => $included])->assertRedirect();

    expect(in_array('Spotify', recurringChargeNames($this->user), true))->toBe($included);
})->with(['covered' => true, 'left out' => false]);

it('keeps them when only the minimum balance changes', function () {
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);

    $this->actingAs($this->user)->patch(route('forecast.accounts.update', $this->checking), ['minimum_balance' => 10000])->assertRedirect();

    expect(recurringChargeNames($this->user))->not->toContain('Spotify');
});

it('forgets them on start over', function () {
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);

    app(ForecastStartOver::class)->startOver($this->user, $this->spaceId);

    expect(recurringChargeNames($this->user))->toContain('Spotify');
});

it('shows a kind the user gives a kept charge at once', function () {
    $netflix = app(RecurringCharges::class)->for($this->user, $this->spaceId)[2];

    $this->actingAs($this->user)->put(route('forecast.recurring-charges.kinds.update'), ['key' => $netflix->key, 'kind' => 'subscription'])->assertRedirect();

    $this->actingAs($this->user)->get(route('transactions.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->loadDeferredProps('recurring-charges', fn (AssertableInertia $reload) => $reload
                ->where('recurringCharges.charges.2.name', 'Netflix')
                ->where('recurringCharges.charges.2.kind', 'subscription')
                ->where('recurringCharges.charges.2.kindSource', 'user')));
});

it('keeps finding no charge too, so a history without one is not worked out on every visit', function () {
    $newcomer = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'paywall_seen_at' => now()]);

    expect(recurringChargeNames($newcomer))->toBe([]);

    recurringChargesHistory($newcomer);

    expect(recurringChargeNames($newcomer))->toBe([]);

    $this->travelTo('2026-11-29 12:01:00');

    expect(recurringChargeNames($newcomer))->toBe(['Mapfre', 'Basic Fit', 'Netflix']);
});

it('forgets them when a file import posts a row, and keeps them for a row the user adds by hand', function (string $source, bool $forgets) {
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);

    $this->actingAs($this->user)->postJson(route('transactions.store'), [
        'account_id' => $this->checking->id,
        'description' => 'Coffee',
        'transaction_date' => '2026-11-25',
        'amount' => -350,
        'currency_code' => 'EUR',
        'source' => $source,
    ])->assertCreated();

    expect(in_array('Spotify', recurringChargeNames($this->user), true))->toBe($forgets);
})->with([
    'imported' => [TransactionSource::Imported->value, true],
    'added by hand' => [TransactionSource::ManuallyCreated->value, false],
]);

it('leaves out of the panel the kept charges of an account deleted since', function () {
    $savings = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Joint', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    bookSpotify($savings, $this->leisure);
    expect(recurringChargeNames($this->user))->toContain('Spotify');

    $savings->delete();

    $this->actingAs($this->user)->get(route('transactions.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->loadDeferredProps('recurring-charges', fn (AssertableInertia $reload) => $reload
                ->has('recurringCharges.charges', 3)
                ->where('recurringCharges.totals', [['currencyCode' => 'EUR', 'monthly' => 16099, 'yearly' => 193188]])));
});

/*
 * Sync adaptation: what is kept is the fork's RecurringCharge field for
 * field (no `categoryId`), and it never holds ciphertext or an account name.
 * A charge's name is the creditor name the bank gave or, without one, the
 * description when it is readable; a description encrypted on the owner's
 * device leaves it empty, for the client to label.
 */
it('keeps the fork\'s fields only, with no ciphertext and no account name', function () {
    $owner = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'paywall_seen_at' => now()]);
    $encrypted = Account::factory()->create(['user_id' => $owner->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR', 'name' => 'U2FsdGVkX1+cipherAccount==', 'name_iv' => 'iv-account']);
    $plain = Account::factory()->create(['user_id' => $owner->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR', 'name' => 'Cuenta Nomina']);
    foreach (['2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11'] as $month) {
        forecastCharge($encrypted, "{$month}-02", -4500, 'U2FsdGVkX1+cipherGym==', null, ['description_iv' => 'iv-gym', 'creditor_name' => null]);
        forecastCharge($encrypted, "{$month}-05", -1599, 'U2FsdGVkX1+cipherNetflix==', null, ['description_iv' => 'iv-netflix', 'creditor_name' => 'Netflix']);
        forecastCharge($plain, "{$month}-08", -1099, 'SPOTIFY P1234', null, ['creditor_name' => null]);
    }
    $spaceId = $owner->activeSpace()->id;

    app(RecurringCharges::class)->for($owner, $spaceId);
    $kept = Cache::get("forecast:recurring-charges:v1:{$owner->id}:{$spaceId}");

    expect($kept)->toHaveCount(3)
        ->and(array_map(fn (array $charge): array => array_keys($charge), $kept))->each->toBe(['key', 'name', 'accountId', 'currencyCode', 'frequency', 'amount', 'monthly', 'yearly', 'lastChargedOn', 'nextChargeOn', 'transactionIds'])
        ->and(collect($kept)->pluck('name')->sort()->values()->all())->toBe(['', 'Netflix', 'SPOTIFY P1234'])
        ->and(json_encode($kept))->not->toContain('cipher')
        ->and(json_encode($kept))->not->toContain('U2FsdGVkX1')
        ->and(json_encode($kept))->not->toContain('Cuenta Nomina');
});

/*
 * Sync adaptation: moving a charge and marking charges seen look their keys
 * up among the kept charges, the ones the panel just showed, without running
 * the detector again, and still act on no key that is not the user's.
 */
it('reads the kept charges for a move and a "seen" right after the panel loads, and still acts on no key of another user', function () {
    $other = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'paywall_seen_at' => now()]);
    recurringChargesHistory($other);
    $foreign = app(RecurringCharges::class)->for($other, $other->activeSpace()->id)[0]->key;

    $this->actingAs($this->user)->get(route('transactions.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->loadDeferredProps('recurring-charges', fn (AssertableInertia $reload) => $reload->has('recurringCharges.charges', 3)));
    $own = app(RecurringCharges::class)->for($this->user, $this->spaceId)[0]->key;

    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    // The detector reads the history by date; a request's other reads of
    // `transactions` (whether any row is encrypted) do not.
    $historyReads = function () use (&$queries): array {
        return collect($queries)->filter(fn (string $sql): bool => str_contains($sql, '`transactions`.`transaction_date`'))->values()->all();
    };

    $this->actingAs($this->user)->put(route('forecast.recurring-charges.kinds.update'), ['key' => $own, 'kind' => 'fixed'])->assertRedirect();
    $this->actingAs($this->user)->post(route('forecast.recurring-charges.views.store'), ['keys' => [$own, $foreign]])->assertRedirect();
    $this->actingAs($this->user)->putJson(route('forecast.recurring-charges.kinds.update'), ['key' => $foreign, 'kind' => 'fixed'])->assertNotFound();

    expect($historyReads())->toBe([])
        ->and(ForecastRecurringKind::query()->pluck('charge_key')->all())->toBe([$own])
        ->and(ForecastRecurringView::query()->pluck('charge_key')->all())->toBe([$own]);

    // Forgotten, the same move runs the detector over the history again.
    app(RecurringCharges::class)->forget($this->user, $this->spaceId);
    $this->actingAs($this->user)->put(route('forecast.recurring-charges.kinds.update'), ['key' => $own, 'kind' => 'subscription'])->assertRedirect();

    expect($historyReads())->not->toBe([]);
});
