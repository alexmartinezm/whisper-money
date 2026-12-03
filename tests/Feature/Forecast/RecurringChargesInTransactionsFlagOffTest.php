<?php

use App\Features\Forecast;
use App\Features\RecurringChargesInTransactions;
use App\Models\ForecastRecurringKind;
use App\Models\ForecastRecurringView;
use App\Models\User;
use App\Services\Forecast\RecurringCharges;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;
use Laravel\Pennant\Middleware\EnsureFeaturesAreActive;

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
        'kinds' => ForecastRecurringKind::query()->orderBy('id')->get(['id', 'charge_key', 'kind', 'source'])->toArray(),
        'views' => ForecastRecurringView::query()->orderBy('id')->get(['id', 'charge_key', 'seen_at'])->toArray(),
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
        'writes' => $writes->map(fn (string $sql): string => preg_match('/^(?:insert(?: ignore)? into|update|delete from) `([a-z_]+)`/i', $sql, $match) ? $match[1] : $sql)
            ->filter(fn (string $table): bool => str_starts_with($table, 'forecast_'))->unique()->sort()->values()->all(),
    ];
}

/*
 * The routes this flag opens answer to it alone (upstream #1458): 404
 * without it, with the Forecast flag on or off. A new route behind the flag
 * joins the list below; one named or placed under the panel's URIs without
 * the flag fails the second case.
 */
it('lists every route the flag opens, each behind the flag alone', function () {
    expect(recurringFlagOffRoutes())->toBe([
        'forecast.recurring-charges.kinds.update' => EnsureFeaturesAreActive::using(RecurringChargesInTransactions::class),
        'forecast.recurring-charges.show' => EnsureFeaturesAreActive::using(RecurringChargesInTransactions::class),
        'forecast.recurring-charges.views.store' => EnsureFeaturesAreActive::using(RecurringChargesInTransactions::class),
    ]);
});

/*
 * `kinds` and `views` are literal paths beside `{key}`, which only takes 40
 * lowercase hex characters: none of the three ever answers for another.
 */
it('sends each of the panel\'s paths to its own route', function (string $method, string $uri, string $name) {
    expect(Route::getRoutes()->match(Request::create($uri, $method))->getName())->toBe($name);
})->with([
    'moving a charge' => ['PUT', '/forecast/recurring-charges/kinds', 'forecast.recurring-charges.kinds.update'],
    'marking charges seen' => ['POST', '/forecast/recurring-charges/views', 'forecast.recurring-charges.views.store'],
    'opening a charge' => ['GET', '/forecast/recurring-charges/'.sha1('gym'), 'forecast.recurring-charges.show'],
]);

it('leaves no route of the panel outside the flag', function () {
    $panelRoutes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => str_starts_with((string) $route->getName(), 'forecast.recurring-charges.')
            || str_starts_with($route->uri(), 'forecast/recurring-charges'))
        ->map(fn (RoutingRoute $route): string => (string) $route->getName())
        ->sort()->values()->all();

    expect($panelRoutes)->toBe(array_keys(recurringFlagOffRoutes()));
});

it('answers 404 on every route the flag opens and writes nothing without it', function (bool $forecast) {
    if ($forecast) {
        Feature::for($this->user)->activate(Forecast::class);
    }

    $charges = app(RecurringCharges::class)->for($this->user, $this->user->activeSpace()->id);
    // One body every route takes: each would store something with the flag on.
    $body = ['key' => $charges[0]->key, 'kind' => 'fixed', 'keys' => [$charges[0]->key]];
    // The parameters a route of the panel takes in its URL.
    $bindings = ['key' => $charges[0]->key];
    $send = function (bool $flagOn) use ($body, $bindings): void {
        foreach (array_keys(recurringFlagOffRoutes()) as $name) {
            $route = Route::getRoutes()->getByName($name);
            $parameters = collect($route->parameterNames())->mapWithKeys(function (string $parameter) use ($bindings, $name): array {
                expect(array_key_exists($parameter, $bindings))->toBeTrue("No fixture for {{$parameter}} of {$name}: add one.");

                return [$parameter => $bindings[$parameter]];
            })->all();

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $response = $this->actingAs($this->user)->json($method, route($name, $parameters), $body);

                // Never a server error either way: a 500 would read as "not a 404".
                expect($response->status())->toBeLessThan(500, "{$method} {$route->uri()} answered {$response->status()}");
                expect($response->status() === 404)->toBe(! $flagOn, "{$method} {$route->uri()} answered {$response->status()}");

                if (! $flagOn) {
                    // Nothing of the charge goes out: not its months, not its transactions.
                    expect($response->json())->not->toHaveKeys(['months', 'transactions'])
                        ->and($response->getContent())->not->toContain('MAPFRE');
                } elseif ($method === 'GET') {
                    expect($response->json('transactions.0.description'))->toBe('MAPFRE HOGAR');
                }
            }
        }
    };
    $before = recurringFlagOffWrites();

    $send(false);

    expect(recurringFlagOffWrites())->toBe($before);

    // With the flag the same requests reach the endpoints and write, and the
    // charge opens: the 404s are the flag's.
    Feature::for($this->user)->activate(RecurringChargesInTransactions::class);
    $send(true);

    expect(recurringFlagOffWrites())->not->toBe($before)
        ->and(ForecastRecurringKind::query()->sole()->charge_key)->toBe($charges[0]->key)
        ->and(ForecastRecurringView::query()->sole()->charge_key)->toBe($charges[0]->key);
})->with(['forecast off' => false, 'forecast on' => true]);

/*
 * Without the Forecast flag the panel runs the forecast's recurring detector
 * over the accounts the forecast would include by default: it reads the
 * forecast's account settings, the charges' kinds and the charges the user
 * has seen, and writes none of them (since upstream #1458 it no longer reads
 * drops or kept charges); moving a charge writes its kind and nothing else,
 * and marking charges seen (upstream #1460) writes the seen charges alone.
 */
it('reads the forecast tables it needs and writes only a charge\'s kind, or the seen charges, with the flag alone', function () {
    Feature::for($this->user)->activate(RecurringChargesInTransactions::class);
    $this->actingAs($this->user)->get(route('transactions.index'))->assertOk();

    $panel = recurringFlagOffQueriesOf(fn () => $this->actingAs($this->user)->get(route('transactions.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('features.forecast', false)
            ->loadDeferredProps('recurring-charges', fn (Assert $reload) => $reload->has('recurringCharges.charges', 3))));

    expect(recurringFlagOffTables($panel))->toBe([
        'reads' => ['forecast_account_settings', 'forecast_recurring_kinds', 'forecast_recurring_views'],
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

    $seen = recurringFlagOffQueriesOf(fn () => $this->actingAs($this->user)
        ->post(route('forecast.recurring-charges.views.store'), ['keys' => [$key]])
        ->assertRedirect());

    expect(recurringFlagOffTables($seen))->toBe([
        'reads' => ['forecast_account_settings'],
        'writes' => ['forecast_recurring_views'],
    ]);

    // Opening a charge (upstream #1459) works it out again and reads its
    // transactions: it writes nothing.
    $detail = recurringFlagOffQueriesOf(fn () => $this->actingAs($this->user)
        ->getJson(route('forecast.recurring-charges.show', $key))
        ->assertOk());

    expect(recurringFlagOffTables($detail))->toBe([
        'reads' => ['forecast_account_settings'],
        'writes' => [],
    ]);
});
