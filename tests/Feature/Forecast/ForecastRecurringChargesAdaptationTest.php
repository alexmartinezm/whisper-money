<?php

use App\Enums\AccountType;
use App\Features\Forecast;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\ForecastRecurringKind;
use App\Models\Space;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ai\AiCategorizationGate;
use App\Services\Forecast\Data\RecurringCharge;
use App\Services\Forecast\RecurringCharges;
use App\Services\TransactionSplitter;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Laravel\Pennant\Feature;

/*
 * The Transactions page's "Recurring charges" panel on this fork (sync
 * adaptation): what it shows and the key a charge is named by never come
 * from a field still encrypted on the owner's device, and "today", which
 * tells a late charge, is the owner's.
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

it('keys a charge whose descriptions and account name are encrypted without any ciphertext', function () {
    $this->travelTo('2026-11-26 12:00:00');
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $checking = recurringAdaptationGym(
        $user,
        ['name' => 'U2FsdGVkX1+cipherAccount==', 'name_iv' => 'iv-account'],
        ['description' => 'U2FsdGVkX1+cipherGym==', 'description_iv' => 'iv-gym', 'creditor_name' => null],
    );

    $charge = collect(app(RecurringCharges::class)->for($user, $user->current_space_id))->sole();

    expect($charge->name)->toBe('')
        ->and($charge->key)->toBe(RecurringCharge::keyOf($checking->id, "~{$checking->id}:out:2"));
});

it('sends the Transactions page panel no ciphertext either', function () {
    $this->travelTo('2026-11-26 12:00:00');
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    Feature::for($user)->activate(Forecast::class);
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
    Feature::for($user)->activate(Forecast::class);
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

/*
 * Upstream #1453 sends the charges nobody classified yet (name, amount,
 * frequency, category) to TypeSafe AI's Jev from the Transactions page. The
 * fork does not take that: a user the AI could work for (the switch on, AI
 * consent given, and every plan is Pro here) opens the panel with every
 * charge unclassified, and nothing is queued, nothing leaves over HTTP and
 * nothing is stored. Bringing the classifier back fails this test.
 */
it('classifies no charge on its own: the panel queues no job and sends no request', function () {
    $this->travelTo('2026-11-26 12:00:00');
    config(['ai_categorization.enabled' => true]);
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $user->recordAiConsent();
    Feature::for($user)->activate(Forecast::class);
    recurringChargesHistory($user);
    // Only what opening the page does is watched, not booking the history.
    Bus::fake();
    Http::fake();

    expect(app(AiCategorizationGate::class)->allows($user))->toBeTrue();

    $this->actingAs($user)->get(route('transactions.index'))->assertInertia(fn (AssertableInertia $page) => $page
        ->loadDeferredProps('recurring-charges', fn (AssertableInertia $reload) => $reload
            ->has('recurringCharges.charges', 3)
            ->where('recurringCharges.charges.0.kind', null)
            ->where('recurringCharges.charges.0.kindSource', null)
            ->where('recurringCharges.charges.2.kindSource', null)));

    Bus::assertNothingDispatched();
    Http::assertNothingSent();
    expect(ForecastRecurringKind::query()->count())->toBe(0)
        ->and(class_exists('App\\Jobs\\ClassifyRecurringChargesJob'))->toBeFalse()
        ->and(class_exists('App\\Services\\Ai\\RecurringChargeKindClassifier'))->toBeFalse()
        ->and(config('ai_categorization.recurring_kind_confidence'))->toBeNull();
});

/*
 * One charge opened from the panel (upstream #1459): its last 12 months and
 * the transactions it was detected from. On this fork a description or an
 * account name may still be encrypted on the owner's device, the window is
 * the owner's, and the transactions are the ones the detector found in the
 * user's active space, as they are when the detail is opened: the charge is
 * the one kept for the panel (upstream #1551), its rows are read afresh.
 */

/**
 * The detail of `$user`'s only charge, or of the one named `$name`.
 *
 * @return array<string, mixed>
 */
function recurringAdaptationDetail(User $user, ?string $name = null): array
{
    $charges = collect(app(RecurringCharges::class)->for($user, $user->activeSpace()->id));
    $charge = $name === null ? $charges->sole() : $charges->firstOrFail(fn (RecurringCharge $charge): bool => $charge->name === $name);

    return test()->actingAs($user)->getJson(route('forecast.recurring-charges.show', $charge->key))->assertOk()->json();
}

it('sends a charge\'s detail no ciphertext: an encrypted description goes out null and an encrypted account name empty', function () {
    $this->travelTo('2026-11-26 12:00:00');
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    recurringAdaptationGym(
        $user,
        ['name' => 'U2FsdGVkX1+cipherAccount==', 'name_iv' => 'iv-account'],
        ['description' => 'U2FsdGVkX1+cipherGym==', 'description_iv' => 'iv-gym', 'creditor_name' => null],
    );

    $detail = recurringAdaptationDetail($user);

    expect($detail['transactions'])->toHaveCount(7)
        ->and(array_unique(array_column($detail['transactions'], 'description'), SORT_REGULAR))->toBe([null])
        ->and(array_unique(array_column($detail['transactions'], 'accountName')))->toBe([''])
        ->and($detail['transactions'][0]['categoryName'])->toBe('Sport')
        ->and(json_encode($detail))->not->toContain('cipher');
});

/*
 * Upstream #1545 lists a charge's transactions from before the 12-month
 * window too, so a semiannual or a yearly charge shows its older payments:
 * those reach the client through the same labels.
 */
it('sends no ciphertext for the payments a semiannual or a yearly charge made before the window', function () {
    $this->travelTo('2026-11-26 12:00:00');
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $checking = Account::factory()->create(['user_id' => $user->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR', 'name' => 'U2FsdGVkX1+cipherAccount==', 'name_iv' => 'iv-account']);
    AccountBalance::factory()->create(['account_id' => $checking->id, 'balance_date' => '2026-11-01', 'balance' => 500000]);
    foreach (['2025-06-03', '2025-12-03', '2026-06-03'] as $date) {
        forecastCharge($checking, $date, -24000, 'U2FsdGVkX1+cipherTax==', null, ['description_iv' => 'iv-tax', 'creditor_name' => null]);
    }
    foreach (['2024-12-02' => -8900, '2025-11-28' => -9400] as $date => $amount) {
        forecastCharge($checking, $date, $amount, 'U2FsdGVkX1+cipherInsurance==', null, ['description_iv' => 'iv-insurance', 'creditor_name' => 'Linea Directa']);
    }

    $all = app(RecurringCharges::class)->for($user, $user->activeSpace()->id);
    $charges = collect($all)->keyBy(fn (RecurringCharge $charge): string => $charge->frequency->value);
    $semiannual = recurringAdaptationDetail($user, '');
    $yearly = recurringAdaptationDetail($user, 'Linea Directa');

    expect($all)->toHaveCount(2)
        ->and($charges->keys()->sort()->values()->all())->toBe(['semiannual', 'yearly'])
        ->and(array_column($semiannual['transactions'], 'date'))->toBe(['2026-06-03', '2025-12-03', '2025-06-03'])
        ->and(array_column($yearly['transactions'], 'date'))->toBe(['2025-11-28', '2024-12-02']);

    foreach ([$semiannual, $yearly] as $detail) {
        expect(array_unique(array_column($detail['transactions'], 'description'), SORT_REGULAR))->toBe([null])
            ->and(array_unique(array_column($detail['transactions'], 'accountName')))->toBe([''])
            ->and(json_encode($detail))->not->toContain('cipher');
    }
});

it('sends a charge\'s detail its description and account name as they are when nothing is encrypted', function () {
    $this->travelTo('2026-11-26 12:00:00');
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    recurringAdaptationGym($user);

    expect(recurringAdaptationDetail($user)['transactions'][0])->toMatchArray(['description' => 'GYM', 'accountName' => 'Checking']);
});

it('reads a charge\'s 12 months up to the owner\'s today, at a moment when UTC is on another day', function (string $timezone, string $now, string $first, string $last) {
    $this->travelTo($now);
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'timezone' => $timezone]);
    recurringAdaptationGym($user);

    $months = array_column(recurringAdaptationDetail($user)['months'], 'month');

    expect($months)->toHaveCount(12)
        ->and($months[0])->toBe($first)
        ->and($months[11])->toBe($last);
})->with([
    // Already December for the owner, still November in UTC.
    'Auckland, just past midnight on 1 December there' => ['Pacific/Auckland', '2026-11-30 11:30:00', '2026-01', '2026-12'],
    // Still November for the owner, already December in UTC.
    'Los Angeles, just before midnight on 30 November there' => ['America/Los_Angeles', '2026-12-01 07:30:00', '2025-12', '2026-11'],
]);

it('never lists a transaction of the user\'s in another space, even on the charge\'s account', function () {
    $this->travelTo('2026-11-26 12:00:00');
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $checking = recurringAdaptationGym($user);
    $elsewhere = Space::factory()->create(['owner_id' => $user->id]);
    $stray = forecastCharge($checking, '2026-11-02', -4500, 'GYM', null, ['creditor_name' => 'Basic Fit', 'space_id' => $elsewhere->id]);

    expect($stray->fresh()->space_id)->toBe($elsewhere->id);

    $detail = recurringAdaptationDetail($user);

    expect($detail['transactions'])->toHaveCount(7)
        ->and(array_column($detail['transactions'], 'id'))->not->toContain($stray->id);
});

it('leaves out a transaction deleted since the panel loaded: the detail reads the kept charge\'s rows afresh', function () {
    $this->travelTo('2026-11-26 12:00:00');
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $checking = recurringAdaptationGym($user);
    $key = collect(app(RecurringCharges::class)->for($user, $user->activeSpace()->id))->sole()->key;
    $deleted = Transaction::query()->where('account_id', $checking->id)->where('transaction_date', '2026-08-02')->sole();
    $deleted->delete();

    $detail = $this->actingAs($user)->getJson(route('forecast.recurring-charges.show', $key))->assertOk()->json();

    expect($detail['transactions'])->toHaveCount(6)
        ->and(array_column($detail['transactions'], 'id'))->not->toContain($deleted->id)
        ->and($detail['months'][8])->toBe(['month' => '2026-08', 'amount' => 0, 'count' => 0]);
});

/*
 * Forecast's detection reads a split's parts as ordinary rows (owner
 * decision, as upstream): once the charges are worked out after the split,
 * the detail lists each part, not the original in the trash. The month the
 * split happened in counts what the parts add up to, as two charges, and
 * "last charge" is one part, not the whole payment. A split forgets no kept
 * charges: while the ones worked out before it are kept, they name the
 * original, which the detail no longer reads, and none of its parts.
 */
it('lists a split charge by its parts, never the original in the trash', function () {
    $this->travelTo('2026-11-26 12:00:00');
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $checking = recurringAdaptationGym($user);
    $original = Transaction::query()->where('account_id', $checking->id)->where('transaction_date', '2026-11-02')->sole();
    $parts = app(TransactionSplitter::class)->split($original, [
        ['amount' => -3000, 'category_id' => $original->category_id],
        ['amount' => -1500, 'category_id' => null],
    ]);

    $detail = recurringAdaptationDetail($user);
    $ids = array_column($detail['transactions'], 'id');

    expect($ids)->toHaveCount(8)
        ->and($ids)->not->toContain($original->id)
        ->and(array_slice($ids, 0, 2))->toEqualCanonicalizing($parts->pluck('id')->all())
        ->and($detail['months'][11])->toBe(['month' => '2026-11', 'amount' => 4500, 'count' => 2])
        ->and($detail['total'])->toBe(7 * 4500)
        ->and($detail['lastCharge'])->toBeIn([3000, 1500]);
});

it('lists neither the original nor its parts for a payment split while the charges worked out before it are kept, and the parts once they are forgotten', function () {
    $this->travelTo('2026-11-26 12:00:00');
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $checking = recurringAdaptationGym($user);
    $charges = app(RecurringCharges::class);
    $key = collect($charges->for($user, $user->activeSpace()->id))->sole()->key;
    $original = Transaction::query()->where('account_id', $checking->id)->where('transaction_date', '2026-11-02')->sole();
    $parts = app(TransactionSplitter::class)->split($original, [
        ['amount' => -3000, 'category_id' => $original->category_id],
        ['amount' => -1500, 'category_id' => null],
    ]);

    $kept = collect($charges->for($user, $user->activeSpace()->id))->sole();
    $stale = $this->actingAs($user)->getJson(route('forecast.recurring-charges.show', $key))->assertOk()->json();
    $staleIds = array_column($stale['transactions'], 'id');

    expect($kept->transactionIds)->toContain($original->id)
        ->and(array_intersect($kept->transactionIds, $parts->pluck('id')->all()))->toBe([])
        ->and($staleIds)->toHaveCount(6)
        ->and($staleIds)->not->toContain($original->id)
        ->and(array_intersect($staleIds, $parts->pluck('id')->all()))->toBe([])
        ->and($stale['months'][11])->toBe(['month' => '2026-11', 'amount' => 0, 'count' => 0])
        ->and($stale['months'][10])->toBe(['month' => '2026-10', 'amount' => 4500, 'count' => 1])
        ->and($stale['lastCharge'])->toBe(4500)
        ->and($stale['total'])->toBe(6 * 4500);

    $charges->forget($user, $user->activeSpace()->id);
    $detail = recurringAdaptationDetail($user);
    $ids = array_column($detail['transactions'], 'id');

    expect($ids)->toHaveCount(8)
        ->and($ids)->not->toContain($original->id)
        ->and(array_slice($ids, 0, 2))->toEqualCanonicalizing($parts->pluck('id')->all())
        ->and($detail['months'][11])->toBe(['month' => '2026-11', 'amount' => 4500, 'count' => 2]);
});
