<?php

use App\Enums\AccountType;
use App\Features\Forecast;
use App\Models\Account;
use App\Models\ForecastRecurringKind;
use App\Models\ForecastRecurringView;
use App\Models\User;
use App\Services\Forecast\Data\RecurringCharge;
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
 * Who reaches the Transactions page's "Recurring charges" panel, and what it
 * costs (sync adaptation). Since upstream #1546 it answers to no flag: every
 * signed-in user gets it, the Forecast flag on or off. Its two writes are
 * closed to the demo account with `block-demo` where upstream has
 * `block-shared`, and its endpoints only ever act on the user's own charges.
 * Each case keeps a history the detector finds three charges in, so a request
 * that writes nothing would write for a user who may.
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
function panelAccessQueriesOf(Closure $request): array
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
 * The panel's routes, found by name or by URI, so one left without a name or
 * outside the names still shows up: name => the middleware that decides who
 * reaches it (`auth`, `verified`, `onboarded`, `subscribed`, `block-demo` and
 * any feature flag).
 *
 * @return array<string, list<string>>
 */
function panelAccessRoutes(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => str_starts_with((string) $route->getName(), 'forecast.recurring-charges.')
            || str_starts_with($route->uri(), 'forecast/recurring-charges'))
        ->mapWithKeys(fn (RoutingRoute $route): array => [(string) $route->getName() => collect($route->gatherMiddleware())
            ->filter(fn (mixed $middleware): bool => is_string($middleware)
                && (in_array($middleware, ['auth', 'verified', 'onboarded', 'subscribed', 'block-demo'], true) || str_starts_with($middleware, EnsureFeaturesAreActive::class)))
            ->values()
            ->all()])
        ->sortKeys()
        ->all();
}

/**
 * Sends every route of the panel a request about `$key`, with one body every
 * route takes (each would store something for a user who may write), as
 * JSON or as the page's own form visit from /transactions.
 *
 * @return array<string, TestResponse>
 */
function panelAccessSend(?User $user, string $key, bool $json): array
{
    $responses = [];

    foreach (array_keys(panelAccessRoutes()) as $name) {
        $route = Route::getRoutes()->getByName($name);
        $parameters = collect($route->parameterNames())->mapWithKeys(function (string $parameter) use ($key, $name): array {
            expect($parameter)->toBe('key', "No fixture for {{$parameter}} of {$name}: add one.");

            return [$parameter => $key];
        })->all();
        $body = ['key' => $key, 'kind' => 'fixed', 'keys' => [$key]];
        $request = ($user ? test()->actingAs($user) : test())->from(route('transactions.index'));

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $responses[$name] = $json
                ? $request->json($method, route($name, $parameters), $body)
                : $request->call($method, route($name, $parameters), $body);

            // Never a server error: a 500 would read as a refusal.
            expect($responses[$name]->status())->toBeLessThan(500, "{$method} {$route->uri()} answered {$responses[$name]->status()}");
        }
    }

    return $responses;
}

/**
 * Every row the panel's endpoints could write.
 *
 * @return array<string, mixed>
 */
function panelAccessWrites(): array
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
function panelAccessTables(array $queries): array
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

function panelAccessOwnKey(User $user): string
{
    return app(RecurringCharges::class)->for($user, $user->activeSpace()->id)[0]->key;
}

/*
 * A new route of the panel joins this list with what gates it. Every one
 * sits behind the Transactions page's own gate (signed in, verified,
 * onboarded, subscribed); the two writes are closed to the demo account;
 * none answers to a feature flag, so the Forecast flag neither opens nor
 * closes any (ForecastFlagOffTest says the same of every forecast.* route).
 */
it('lists every route of the panel with what gates it: the Transactions page\'s gate, the writes closed to the demo account, no flag', function () {
    expect(panelAccessRoutes())->toBe([
        'forecast.recurring-charges.kinds.update' => ['auth', 'verified', 'onboarded', 'subscribed', 'block-demo'],
        'forecast.recurring-charges.show' => ['auth', 'verified', 'onboarded', 'subscribed'],
        'forecast.recurring-charges.views.store' => ['auth', 'verified', 'onboarded', 'subscribed', 'block-demo'],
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

/*
 * The panel costs the page's first response nothing: the flags are read in
 * the one query the shared props make, and the charges come after, in their
 * own deferred request (RecurringChargesInTransactionsTest loads them).
 */
it('reads the flags in one query and no forecast table on the Transactions page\'s first response, the charges coming after', function (bool $forecast) {
    if ($forecast) {
        Feature::for($this->user)->activate(Forecast::class);
    }

    // The first load stores the flags' rows.
    $this->actingAs($this->user)->get(route('transactions.index'))->assertOk();

    $queries = panelAccessQueriesOf(function (): void {
        $response = $this->actingAs($this->user)->get(route('transactions.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->missing('recurringCharges'));

        expect(data_get($response->viewData('page'), 'deferredProps.recurring-charges'))->toBe(['recurringCharges'])
            ->and(data_get($response->viewData('page'), 'onceProps'))->toHaveKey('recurringCharges');
    });

    $flagQueries = collect($queries)->filter(fn (string $sql): bool => str_contains($sql, '`features`'))->values();

    expect($flagQueries)->toHaveCount(1)
        ->and($flagQueries->first())->toStartWith('select')
        ->and(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'forecast_')))->toBeFalse();
})->with(['forecast off' => false, 'forecast on' => true]);

it('writes nothing for a guest and sends them to sign up or log in', function (bool $json) {
    $key = panelAccessOwnKey($this->user);
    $before = panelAccessWrites();

    $responses = panelAccessSend(null, $key, $json);

    foreach ($responses as $name => $response) {
        if ($json) {
            expect($response->status())->toBe(401, "{$name} answered {$response->status()}");
        } else {
            expect($response->headers->get('Location'))->toBeIn([route('register'), route('login')], "{$name} sent the guest elsewhere");
        }

        expect($response->getContent())->not->toContain('MAPFRE');
    }

    expect(panelAccessWrites())->toBe($before);
})->with(['as JSON' => true, 'as a page visit' => false]);

it('writes nothing for the demo account: 403 to JSON, back with the demo error otherwise, and still opens a charge', function (bool $json) {
    config(['app.demo.email' => 'demo@whisper.money']);
    $this->user->forceFill(['email' => 'demo@whisper.money'])->save();
    $key = panelAccessOwnKey($this->user);
    $before = panelAccessWrites();

    $responses = panelAccessSend($this->user, $key, $json);

    foreach (['forecast.recurring-charges.kinds.update', 'forecast.recurring-charges.views.store'] as $write) {
        if ($json) {
            $responses[$write]->assertForbidden();
        } else {
            $responses[$write]->assertRedirect(route('transactions.index'))->assertSessionHasErrors('demo');
        }
    }

    // Opening a charge writes nothing, so the demo account keeps it.
    $responses['forecast.recurring-charges.show']->assertOk();

    expect(array_keys($responses))->toBe(array_keys(panelAccessRoutes()))
        ->and(panelAccessWrites())->toBe($before);
})->with(['as JSON' => true, 'as a page visit' => false]);

it('writes with the same requests for an ordinary user, so the demo account\'s refusal is block-demo\'s', function (bool $json) {
    $key = panelAccessOwnKey($this->user);

    $responses = panelAccessSend($this->user, $key, $json);

    foreach (['forecast.recurring-charges.kinds.update', 'forecast.recurring-charges.views.store'] as $write) {
        $responses[$write]->assertRedirect(route('transactions.index'))->assertSessionHasNoErrors();
    }
    $responses['forecast.recurring-charges.show']->assertOk();

    expect(ForecastRecurringKind::query()->sole()->charge_key)->toBe($key)
        ->and(ForecastRecurringView::query()->sole()->charge_key)->toBe($key);
})->with(['as JSON' => true, 'as a page visit' => false]);

/*
 * Another user's charge, named by its own key: moving and opening it read it
 * as missing; marking it seen drops it and answers as for one of the user's
 * own (MarkRecurringChargesSeenRequest), so the answer never tells which keys
 * name a charge. Nothing is stored and nothing of that charge goes out.
 */
it('acts on no charge of another user: 404 on moving and opening it, dropped when marked seen', function () {
    $other = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'paywall_seen_at' => now()]);
    $account = Account::factory()->create(['user_id' => $other->id, 'name' => 'Checking', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    foreach (['2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11'] as $month) {
        forecastCharge($account, "{$month}-08", -1099, 'SPOTIFY P1234', forecastExpenseCategory($other), ['creditor_name' => 'Spotify']);
    }
    $foreign = collect(app(RecurringCharges::class)->for($other, $other->activeSpace()->id))
        ->firstOrFail(fn (RecurringCharge $charge): bool => $charge->name === 'Spotify')->key;
    $before = panelAccessWrites();

    $responses = panelAccessSend($this->user, $foreign, true);

    expect(collect($responses)->map(fn (TestResponse $response): int => $response->status())->all())->toBe([
        'forecast.recurring-charges.kinds.update' => 404,
        'forecast.recurring-charges.show' => 404,
        'forecast.recurring-charges.views.store' => 302,
    ])
        ->and($responses['forecast.recurring-charges.views.store']->headers->get('Location'))->toBe(route('transactions.index'))
        ->and(panelAccessWrites())->toBe($before);

    foreach ($responses as $response) {
        expect($response->getContent())->not->toContain('SPOTIFY')
            ->and($response->getContent())->not->toContain('Spotify');
    }

    // The user's own key, the same way, is marked seen: the answer is the same.
    $this->actingAs($this->user)->from(route('transactions.index'))
        ->post(route('forecast.recurring-charges.views.store'), ['keys' => [panelAccessOwnKey($this->user)]])
        ->assertRedirect(route('transactions.index'));

    expect(ForecastRecurringView::query()->sole()->user_id)->toBe($this->user->id);
});

/*
 * Without the Forecast flag the panel runs the forecast's recurring detector
 * over the accounts the forecast would include by default: it reads the
 * forecast's account settings, the charges' kinds and the charges the user
 * has seen, and writes none of them (since upstream #1458 it no longer reads
 * drops or kept charges); moving a charge writes its kind and nothing else,
 * and marking charges seen (upstream #1460) writes the seen charges alone.
 * The panel keeps the charges it worked out (upstream #1551), so a move, a
 * "seen" and a charge's detail right after it read no account settings.
 */
it('reads the forecast tables it needs and writes only a charge\'s kind, or the seen charges, without the Forecast flag', function () {
    $this->actingAs($this->user)->get(route('transactions.index'))->assertOk();

    $panel = panelAccessQueriesOf(fn () => $this->actingAs($this->user)->get(route('transactions.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('features.forecast', false)
            ->loadDeferredProps('recurring-charges', fn (Assert $reload) => $reload->has('recurringCharges.charges', 3))));

    expect(panelAccessTables($panel))->toBe([
        'reads' => ['forecast_account_settings', 'forecast_recurring_kinds', 'forecast_recurring_views'],
        'writes' => [],
    ]);

    $key = app(RecurringCharges::class)->for($this->user, $this->user->activeSpace()->id)[2]->key;
    $move = panelAccessQueriesOf(fn () => $this->actingAs($this->user)
        ->put(route('forecast.recurring-charges.kinds.update'), ['key' => $key, 'kind' => 'fixed'])
        ->assertRedirect());

    expect(panelAccessTables($move))->toBe([
        'reads' => ['forecast_recurring_kinds'],
        'writes' => ['forecast_recurring_kinds'],
    ]);

    $seen = panelAccessQueriesOf(fn () => $this->actingAs($this->user)
        ->post(route('forecast.recurring-charges.views.store'), ['keys' => [$key]])
        ->assertRedirect());

    expect(panelAccessTables($seen))->toBe([
        'reads' => [],
        'writes' => ['forecast_recurring_views'],
    ]);

    // Opening a charge (upstream #1459) reads the kept charge and its
    // transactions: it writes nothing.
    $detail = panelAccessQueriesOf(fn () => $this->actingAs($this->user)
        ->getJson(route('forecast.recurring-charges.show', $key))
        ->assertOk());

    expect(panelAccessTables($detail))->toBe([
        'reads' => [],
        'writes' => [],
    ]);
});
