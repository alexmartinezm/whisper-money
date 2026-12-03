<?php

use App\Features\Forecast;
use App\Features\RecurringChargesInTransactions;
use App\Http\Middleware\EnsureAnyFeatureIsActive;
use App\Models\ForecastDismissal;
use App\Models\ForecastEstimateAdjustment;
use App\Models\ForecastRecurringDrop;
use App\Models\ForecastRecurringKind;
use App\Models\User;
use App\Services\Forecast\RecurringCharges;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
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

it('costs the Transactions page no query with the flag on either: the charges come after, deferred', function (bool $forecast) {
    if ($forecast) {
        Feature::for($this->user)->activate(Forecast::class);
    }

    $this->actingAs($this->user)->get(route('transactions.index'))->assertOk();
    $off = recurringFlagOffQueriesOf(fn () => $this->actingAs($this->user)->get(route('transactions.index'))->assertOk());

    Feature::for($this->user)->activate(RecurringChargesInTransactions::class);
    $on = recurringFlagOffQueriesOf(fn () => $this->actingAs($this->user)->get(route('transactions.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('features.recurringInTransactions', true)));

    expect($on)->toBe($off);
})->with(['forecast off' => false, 'forecast on' => true]);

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

/**
 * The routes the panel's flag opens, found by their middleware, so a new one
 * behind it shows up here: name => the middleware that gates it.
 *
 * @return array<string, string>
 */
function recurringFlagOffRoutes(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->mapWithKeys(fn (RoutingRoute $route): array => [(string) $route->getName() => collect($route->gatherMiddleware())
            ->first(fn (mixed $middleware): bool => is_string($middleware) && str_contains($middleware, RecurringChargesInTransactions::class))])
        ->filter()
        ->sortKeys()
        ->all();
}

/**
 * Every row the panel's endpoints could write.
 *
 * @return array<string, mixed>
 */
function recurringFlagOffWrites(): array
{
    return [
        'kinds' => ForecastRecurringKind::query()->orderBy('id')->get(['id', 'kind', 'source'])->toArray(),
        'drops' => ForecastRecurringDrop::query()->orderBy('id')->pluck('id')->all(),
        'dismissals' => ForecastDismissal::query()->orderBy('id')->pluck('id')->all(),
        'adjustments' => ForecastEstimateAdjustment::query()->orderBy('id')->get(['id', 'amount'])->toArray(),
    ];
}

/**
 * The forecast_* tables a list of statements reads and writes.
 *
 * @param  list<string>  $queries
 * @return array{reads: list<string>, writes: list<string>}
 */
function recurringFlagOffTables(array $queries): array
{
    $tables = fn (Collection $sql): array => $sql
        ->flatMap(fn (string $statement): array => preg_match_all('/`(forecast_[a-z_]+)`/', $statement, $matches) ? $matches[1] : [])
        ->unique()->sort()->values()->all();
    [$writes, $reads] = collect($queries)->partition(fn (string $sql): bool => (bool) preg_match('/^(insert|update|delete)/i', $sql));

    return [
        'reads' => $tables($reads),
        'writes' => $writes->map(fn (string $sql): string => preg_match('/^(?:insert into|update|delete from) `([a-z_]+)`/i', $sql, $match) ? $match[1] : $sql)
            ->filter(fn (string $table): bool => str_starts_with($table, 'forecast_'))->unique()->sort()->values()->all(),
    ];
}

/*
 * Upstream #1454 opens keeping, dropping and classifying a charge to a user
 * with either flag (EnsureAnyFeatureIsActive), so until #1458 narrows the
 * gate the Forecast flag alone also opens them; with neither flag they all
 * answer 404 and write nothing.
 */
it('lists every route the flag opens, each with its gate', function () {
    $either = EnsureAnyFeatureIsActive::using(Forecast::class, RecurringChargesInTransactions::class);

    expect(recurringFlagOffRoutes())->toBe([
        'forecast.recurring-charges.drops.destroy' => $either,
        'forecast.recurring-charges.drops.store' => $either,
        'forecast.recurring-charges.keeps.destroy' => $either,
        'forecast.recurring-charges.keeps.store' => $either,
        'forecast.recurring-charges.kinds.update' => $either,
    ]);
});

it('answers 404 on every route the flag opens and writes nothing with neither flag', function () {
    $charges = app(RecurringCharges::class)->for($this->user, $this->user->activeSpace()->id);
    $drop = ForecastRecurringDrop::factory()->create(['user_id' => $this->user->id, 'space_id' => $this->user->activeSpace()->id, 'charge_key' => $charges[2]->key]);
    $body = ['key' => $charges[0]->key, 'kind' => 'fixed'];
    $send = function (bool $flagOn) use ($drop, $body): void {
        // Undoing go last, so the writes still find their rows.
        $routes = collect(recurringFlagOffRoutes())->keys()->sortBy(fn (string $name): int => str_ends_with($name, 'destroy') ? 1 : 0);

        foreach ($routes as $name) {
            $route = Route::getRoutes()->getByName($name);
            $parameters = in_array('drop', $route->parameterNames(), true) ? ['drop' => $drop] : [];

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $status = $this->actingAs($this->user)->json($method, route($name, $parameters), $body)->status();

                expect($status === 404)->toBe(! $flagOn, "{$method} {$route->uri()} answered {$status}");
            }
        }
    };
    $before = recurringFlagOffWrites();

    $send(false);

    expect(recurringFlagOffWrites())->toBe($before);

    // With the flag the same requests reach the endpoints and write: the 404s are the flag's.
    Feature::for($this->user)->activate(RecurringChargesInTransactions::class);
    $send(true);

    expect(recurringFlagOffWrites())->not->toBe($before)
        ->and(ForecastRecurringKind::query()->count())->toBe(1);
});

/*
 * Without the Forecast flag the panel runs the forecast's recurring detector
 * over the accounts the forecast would include by default: it reads the
 * forecast's settings, drops, kept charges and kinds and writes none of
 * them; moving a charge writes its kind and nothing else.
 */
it('reads the forecast tables it needs and writes only a charge\'s kind with the flag alone', function () {
    Feature::for($this->user)->activate(RecurringChargesInTransactions::class);
    $this->actingAs($this->user)->get(route('transactions.index'))->assertOk();

    $panel = recurringFlagOffQueriesOf(fn () => $this->actingAs($this->user)->get(route('transactions.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('features.forecast', false)
            ->loadDeferredProps('recurring-charges', fn (Assert $reload) => $reload->has('recurringCharges.charges', 3))));

    expect(recurringFlagOffTables($panel))->toBe([
        'reads' => ['forecast_account_settings', 'forecast_dismissals', 'forecast_recurring_drops', 'forecast_recurring_kinds'],
        'writes' => [],
    ]);

    $key = app(RecurringCharges::class)->for($this->user, $this->user->activeSpace()->id)[2]->key;
    $move = recurringFlagOffQueriesOf(fn () => $this->actingAs($this->user)
        ->put(route('forecast.recurring-charges.kinds.update'), ['key' => $key, 'kind' => 'fixed'])
        ->assertRedirect());

    expect(recurringFlagOffTables($move))->toBe([
        'reads' => ['forecast_account_settings', 'forecast_recurring_kinds'],
        'writes' => ['forecast_recurring_kinds'],
    ]);
});
