<?php

use App\Features\Forecast;
use App\Features\RecurringChargesInTransactions;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;

/*
 * The "Recurring charges" panel ships dark: with the
 * `RecurringChargesInTransactions` flag off, the Transactions page neither
 * sends nor computes the charges, even when a client asks for them by name,
 * and it reads the flags in the one query the shared props already make
 * (sync adaptation: the flag joins HandleInertiaRequests' single
 * Feature::values() call). Each case keeps a history the detector finds
 * three charges in, so the same request with the flag on is not vacuous.
 */

beforeEach(function () {
    $this->travelTo('2026-11-26 12:00:00');

    $this->user = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'paywall_seen_at' => now()]);
    recurringChargesHistory($this->user);
});

/**
 * The SQL of every query a request runs, with the flags read afresh.
 *
 * @return list<string>
 */
function recurringFlagOffQueriesOf(Closure $request): array
{
    Feature::flushCache();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $request();

    return $queries;
}

/**
 * Asks the Transactions page for its `recurringCharges` prop alone, the way
 * the client loads a deferred prop.
 */
function recurringFlagOffPartialReload(User $user): TestResponse
{
    $version = test()->flushHeaders()->actingAs($user)->get(route('transactions.index'))->viewData('page')['version'];

    return test()->actingAs($user)->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) $version,
        'X-Inertia-Partial-Component' => 'transactions/index',
        'X-Inertia-Partial-Data' => 'recurringCharges',
    ])->get(route('transactions.index'));
}

it('sends no recurring charges and reads the flags once on the Transactions page without the flag', function (bool $forecast) {
    if ($forecast) {
        Feature::for($this->user)->activate(Forecast::class);
    }

    // The first load stores the flag's `false` row along with the others.
    $this->actingAs($this->user)->get(route('transactions.index'))->assertOk();

    $queries = recurringFlagOffQueriesOf(function (): void {
        $response = $this->actingAs($this->user)->get(route('transactions.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('recurringCharges')
                ->where('features.recurringInTransactions', false));

        expect(data_get($response->viewData('page'), 'deferredProps.recurring-charges'))->toBeNull()
            ->and(data_get($response->viewData('page'), 'onceProps.recurringCharges'))->toBeNull();
    });

    $flagQueries = collect($queries)->filter(fn (string $sql): bool => str_contains($sql, '`features`'))->values();

    expect($flagQueries)->toHaveCount(1)
        ->and($flagQueries->first())->toStartWith('select')
        ->and(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'forecast_')))->toBeFalse();
})->with(['forecast off' => false, 'forecast on' => true]);

it('costs the Transactions page no query with the flag on either: the charges come after, deferred', function () {
    Feature::for($this->user)->activate(Forecast::class);
    $this->actingAs($this->user)->get(route('transactions.index'))->assertOk();
    $off = recurringFlagOffQueriesOf(fn () => $this->actingAs($this->user)->get(route('transactions.index'))->assertOk());

    Feature::for($this->user)->activate(RecurringChargesInTransactions::class);
    $on = recurringFlagOffQueriesOf(fn () => $this->actingAs($this->user)->get(route('transactions.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('features.recurringInTransactions', true)));

    expect($on)->toBe($off);
});

it('computes nothing when a client asks for the charges by name without the flag', function () {
    Feature::for($this->user)->activate(Forecast::class);

    $queries = recurringFlagOffQueriesOf(fn () => recurringFlagOffPartialReload($this->user)
        ->assertOk()
        ->assertJsonMissingPath('props.recurringCharges'));

    expect(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'forecast_')))->toBeFalse();

    // With the flag on the same request computes them: the case is not vacuous.
    Feature::for($this->user)->activate(RecurringChargesInTransactions::class);

    $queries = recurringFlagOffQueriesOf(fn () => recurringFlagOffPartialReload($this->user)
        ->assertOk()
        ->assertJsonCount(3, 'props.recurringCharges.charges'));

    expect(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'forecast_')))->toBeTrue();
});
