<?php

use App\Enums\ApiCredential;
use App\Features\CustomDashboards;
use App\Http\Requests\Widgets\LoadLazyWidgetDataRequest;
use App\Models\Account;
use App\Models\ApiRequest;
use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WidgetDefinition;
use App\Services\Widgets\WidgetPreviewPayload;
use App\Services\Widgets\WidgetRules;
use Laravel\Pennant\Feature;

/**
 * A widget of $user's whose card reads their accounts and whose detail view
 * loads their transactions on demand, every page of them.
 */
function lazyRowsWidget(User $user): WidgetDefinition
{
    return WidgetDefinition::factory()->for($user)->reading([
        'accounts' => ['endpoint' => 'GET /accounts'],
        'rows' => ['endpoint' => 'GET /transactions', 'params' => ['from' => '{{range.from}}', 'to' => '{{range.to}}'], 'paginate' => 'all', 'lazy' => true],
    ])->create();
}

/**
 * One transaction of $user's on each of $dates.
 *
 * @return list<Transaction>
 */
function transactionsOn(User $user, string ...$dates): array
{
    $account = Account::factory()->create(['user_id' => $user->id]);

    return array_map(fn (string $date): Transaction => Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'transaction_date' => $date,
    ]), $dates);
}

/**
 * An onboarded user with the CustomDashboards flag, the only gate on user widgets.
 *
 * @param  array<string, mixed>  $attributes
 */
function lazyOwner(array $attributes = []): User
{
    $user = User::factory()->onboarded()->create($attributes);
    Feature::for($user)->activate(CustomDashboards::class);

    return $user;
}

/**
 * The route of $widget's lazy call $key, with $params JSON-encoded as the page sends them.
 *
 * @param  array<string, mixed>|null  $params
 * @param  array<string, mixed>  $query
 */
function lazyRoute(WidgetDefinition $widget, string $key, ?array $params = null, array $query = []): string
{
    return route('widgets.data.lazy', [
        'widget' => $widget,
        'key' => $key,
        ...($params === null ? [] : ['params' => json_encode($params)]),
        ...$query,
    ]);
}

describe('the data read with the dashboard', function () {
    it('leaves the lazy calls out, for one widget and for the whole dashboard', function () {
        $user = lazyOwner();
        $widget = lazyRowsWidget($user);
        $dashboard = Dashboard::factory()->for($user)->create();
        DashboardWidget::factory()->for($dashboard)->create(['system_widget' => null, 'widget_definition_id' => $widget->id, 'width' => '1/2', 'height' => 'm']);

        $this->actingAs($user)->getJson(route('widgets.data', $widget))
            ->assertOk()
            ->assertJsonPath('data.accounts.status', 200)
            ->assertJsonMissingPath('data.rows');
        $this->actingAs($user)->getJson(route('dashboards.widgets.data', $dashboard))
            ->assertOk()
            ->assertJsonPath("widgets.{$widget->id}.data.accounts.status", 200)
            ->assertJsonMissingPath("widgets.{$widget->id}.data.rows");

        expect(ApiRequest::query()->pluck('endpoint')->all())->toBe(['api.v1.accounts.index', 'api.v1.accounts.index']);
    });

    it('answers an empty object for a widget whose every call is lazy', function () {
        $user = lazyOwner();
        $widget = WidgetDefinition::factory()->for($user)->reading([
            'rows' => ['endpoint' => 'GET /transactions', 'lazy' => true],
        ])->create();

        $this->actingAs($user)->getJson(route('widgets.data', $widget))
            ->assertOk()
            ->assertExactJson(['revision' => 1, 'data' => []]);

        expect(ApiRequest::query()->count())->toBe(0);
    });
});

describe('loading a lazy call', function () {
    it('reads it with the manifest\'s params and the dashboard\'s range, data only', function () {
        $user = lazyOwner();
        [$october] = transactionsOn($user, '2026-10-10', '2026-11-10');
        $widget = lazyRowsWidget($user);

        $response = $this->actingAs($user)
            ->getJson(lazyRoute($widget, 'rows', query: ['range' => ['from' => '2026-10-01', 'to' => '2026-10-31']]))
            ->assertOk()
            ->assertJsonPath('revision', 1)
            ->assertJsonPath('key', 'rows')
            ->assertJsonPath('status', 200)
            ->assertJsonCount(1, 'body.data')
            ->assertJsonPath('body.data.0.id', $october->id)
            ->assertJsonPath('body.truncated', false);

        expect(array_keys($response->json()))->toBe(['revision', 'key', 'status', 'body'])
            ->and($response->getContent())->not->toContain($widget->compiled_js);
    });

    it('reads it with the params the widget passes over the manifest\'s', function () {
        $this->travelTo('2026-11-20 12:00:00');
        $user = lazyOwner();
        [$june, , $november] = transactionsOn($user, '2026-06-10', '2025-06-10', '2026-11-10');
        $widget = lazyRowsWidget($user);

        $this->actingAs($user)
            ->getJson(lazyRoute($widget, 'rows', ['from' => '2026-01-01']))
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonCount(2, 'body.data')
            ->assertJsonPath('body.data.0.id', $november->id)
            ->assertJsonPath('body.data.1.id', $june->id);
    });

    it('fills the dashboard variables in the params it passes', function () {
        $user = lazyOwner();
        [, $november] = transactionsOn($user, '2026-10-10', '2026-11-10');

        $this->actingAs($user)
            ->getJson(lazyRoute(lazyRowsWidget($user), 'rows', ['from' => '{{range.to}}', 'to' => '2026-12-31'], ['range' => ['from' => '2026-10-01', 'to' => '2026-11-01']]))
            ->assertOk()
            ->assertJsonCount(1, 'body.data')
            ->assertJsonPath('body.data.0.id', $november->id);
    });

    it('answers the endpoint\'s own refusal of a param value as the API would', function () {
        $user = lazyOwner();

        $this->actingAs($user)
            ->getJson(lazyRoute(lazyRowsWidget($user), 'rows', ['from' => 'not a date']))
            ->assertOk()
            ->assertJsonPath('status', 422)
            ->assertJsonStructure(['body' => ['message', 'errors' => ['from']]]);
    });

    it('refuses a param the endpoint does not take, or of the wrong kind, as a saved manifest would', function (array $params, string $field, string $message) {
        $user = lazyOwner();

        $this->actingAs($user)
            ->getJson(lazyRoute(lazyRowsWidget($user), 'rows', $params))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field => $message]);

        expect(ApiRequest::query()->count())->toBe(0);
    })->with([
        'another endpoint' => [['endpoint' => 'GET /spaces'], 'data.rows.params.endpoint', 'GET /transactions has no parameter "endpoint".'],
        'paginate' => [['paginate' => 'all'], 'data.rows.params.paginate', 'GET /transactions has no parameter "paginate".'],
        'unknown variable' => [['from' => '{{today}}'], 'data.rows.params.from', '{{today}} is not a dashboard variable.'],
        'a list for a value' => [['from' => ['2026-01-01']], 'data.rows.params.from', 'The from parameter must be a string, a number or a boolean.'],
        'a cursor on a whole list' => [['limit' => 5], 'data.rows.params.limit', 'paginate "all" reads the whole list, so it takes no limit.'],
    ]);

    it('cannot switch on reading every page: a call the manifest reads one page of stays one page', function () {
        $user = lazyOwner();
        transactionsOn($user, '2026-10-01', '2026-10-02', '2026-10-03');
        $widget = WidgetDefinition::factory()->for($user)->reading([
            'page' => ['endpoint' => 'GET /transactions', 'params' => ['limit' => 1], 'lazy' => true],
        ])->create();

        $this->actingAs($user)
            ->getJson(lazyRoute($widget, 'page', ['from' => '2026-01-01']))
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonCount(1, 'body.data')
            ->assertJsonMissingPath('body.truncated');

        // A larger page only within what the endpoint's own rules allow.
        $this->actingAs($user)
            ->getJson(lazyRoute($widget, 'page', ['limit' => 100_000]))
            ->assertOk()
            ->assertJsonPath('status', 422)
            ->assertJsonStructure(['body' => ['errors' => ['limit']]]);
    });

    it('refuses params that are not a JSON object of bounded params', function (string $params) {
        $user = lazyOwner();

        $this->actingAs($user)
            ->getJson(route('widgets.data.lazy', ['widget' => lazyRowsWidget($user), 'key' => 'rows', 'params' => $params]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('params');

        expect(ApiRequest::query()->count())->toBe(0);
    })->with([
        'not json' => '{from',
        'a list' => '["2026-01-01"]',
        'a string' => '"x"',
        'too long' => json_encode(['search' => str_repeat('x', LoadLazyWidgetDataRequest::MaxParamsLength)]),
        'too many' => json_encode(array_fill_keys(array_map(fn (int $index): string => "p{$index}", range(0, LoadLazyWidgetDataRequest::MaxParams)), 1)),
        'a name no endpoint has' => json_encode(['from[0]' => '2026-01-01']),
        'a name too long' => json_encode([str_repeat('p', LoadLazyWidgetDataRequest::MaxNameLength + 1) => 1]),
        'a value too long' => json_encode(['search' => str_repeat('x', LoadLazyWidgetDataRequest::MaxValueLength + 1)]),
        'an object' => json_encode(['from' => ['date' => '2026-01-01']]),
        'a nested list' => json_encode(['account_ids' => [['a']]]),
        'a list of booleans' => json_encode(['account_ids' => [true]]),
        'a long list' => json_encode(['account_ids' => array_fill(0, LoadLazyWidgetDataRequest::MaxListItems + 1, 1)]),
        'null' => json_encode(['from' => null]),
    ]);

    it('refuses params sent as anything but one string, never failing on them', function (array $params) {
        $user = lazyOwner();

        // params[from]=2026-01-01 and its kin reach the request as arrays.
        $this->actingAs($user)
            ->getJson(route('widgets.data.lazy', ['widget' => lazyRowsWidget($user), 'key' => 'rows', 'params' => $params]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['params' => 'The params field must be a string.']);

        expect(ApiRequest::query()->count())->toBe(0);
    })->with([
        'a named entry' => [['from' => '2026-01-01']],
        'params[x]=1' => [['x' => '1']],
        'a list' => [['2026-01-01', '2026-12-31']],
        'nested' => [['from' => ['date' => '2026-01-01']]],
        'empty entries' => [['']],
    ]);

    it('refuses a param name with a trailing newline by its own name rule', function () {
        $user = lazyOwner();

        $this->actingAs($user)
            ->getJson(lazyRoute(lazyRowsWidget($user), 'rows', ["from\n" => '2026-01-01']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['params' => 'Each param is named like an endpoint parameter, such as "from".']);

        expect(ApiRequest::query()->count())->toBe(0);
    });

    it('only loads the calls the manifest marks lazy', function (string $key) {
        $user = lazyOwner();

        $this->actingAs($user)
            ->getJson(lazyRoute(lazyRowsWidget($user), $key))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['key' => "The widget's manifest declares no lazy data call named \"{$key}\"."]);

        expect(ApiRequest::query()->count())->toBe(0);
    })->with(['a call read with the dashboard' => 'accounts', 'an undeclared one' => 'spaces']);

    it('takes the endpoint from the stored manifest only, whatever else the request carries', function () {
        $user = lazyOwner();

        $this->actingAs($user)
            ->getJson(lazyRoute(lazyRowsWidget($user), 'rows', query: ['endpoint' => 'GET /accounts', 'data' => ['rows' => ['endpoint' => 'GET /accounts']]]))
            ->assertOk()
            ->assertJsonPath('status', 200);

        expect(ApiRequest::query()->pluck('endpoint')->all())->toBe(['api.v1.transactions.index']);
    });

    it('records the call in api_requests as a dashboard one and counts it against the gateway limit', function () {
        config(['widgets.gateway.calls_per_minute' => 1]);
        $user = lazyOwner();
        $widget = lazyRowsWidget($user);

        $this->actingAs($user)->getJson(lazyRoute($widget, 'rows'))->assertOk()->assertJsonPath('status', 200);
        $this->actingAs($user)->getJson(lazyRoute($widget, 'rows'))->assertOk()->assertJsonPath('status', 429);

        expect(ApiRequest::query()->get(['user_id', 'method', 'endpoint', 'credential', 'status'])->toArray())->toBe([
            ['user_id' => $user->id, 'method' => 'GET', 'endpoint' => 'api.v1.transactions.index', 'credential' => ApiCredential::Dashboard->value, 'status' => 200],
            ['user_id' => $user->id, 'method' => 'GET', 'endpoint' => 'api.v1.transactions.index', 'credential' => ApiCredential::Dashboard->value, 'status' => 429],
        ]);
    });

    it('reads at most the row budget of one resolution per load', function () {
        config(['widgets.gateway.max_rows_per_resolution' => 2]);
        $user = lazyOwner();
        transactionsOn($user, '2026-10-01', '2026-10-02', '2026-10-03');

        $this->actingAs($user)
            ->getJson(lazyRoute(lazyRowsWidget($user), 'rows', ['from' => '2026-01-01', 'to' => '2026-12-31']))
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonCount(2, 'body.data')
            ->assertJsonPath('body.truncated', true);
    });

    it('throttles the loads of all of a user\'s widgets together', function () {
        config(['widgets.lazy.loads_per_minute' => 2]);
        $user = lazyOwner();
        $first = lazyRowsWidget($user);
        $second = lazyRowsWidget($user);

        $this->actingAs($user)->getJson(lazyRoute($first, 'rows'))->assertOk();
        $this->actingAs($user)->getJson(lazyRoute($second, 'rows'))->assertOk();
        $this->actingAs($user)->getJson(lazyRoute($first, 'rows', ['from' => '2026-01-01']))->assertTooManyRequests();

        expect(ApiRequest::query()->count())->toBe(2);

        // Another user has their own.
        $other = lazyOwner();
        $this->actingAs($other)->getJson(lazyRoute(lazyRowsWidget($other), 'rows'))->assertOk();

    });

    it('reads only the user\'s own rows, whatever ids the widget passes', function () {
        $user = lazyOwner();
        $other = lazyOwner();
        [$theirs] = transactionsOn($other, '2026-10-10');
        $widget = WidgetDefinition::factory()->for($user)->reading([
            'balances' => ['endpoint' => 'GET /accounts/{account}/balances', 'params' => ['account' => Account::factory()->create(['user_id' => $user->id])->id], 'lazy' => true],
        ])->create();

        $this->actingAs($user)
            ->getJson(lazyRoute($widget, 'balances', ['account' => $theirs->account_id]))
            ->assertOk()
            ->assertJsonPath('status', 404);
    });

    it('answers another user\'s widget as the data route does: it does not exist', function () {
        $widget = lazyRowsWidget(lazyOwner());
        $other = lazyOwner();

        $this->actingAs($other)->getJson(route('widgets.data', $widget))->assertNotFound();
        $this->actingAs($other)->getJson(lazyRoute($widget, 'rows'))->assertNotFound();

        expect(ApiRequest::query()->count())->toBe(0);
    });

    it('is refused to its owner without the flag, as the data route is', function () {
        $user = User::factory()->onboarded()->create();
        $widget = lazyRowsWidget($user);

        $this->actingAs($user)->getJson(route('widgets.data', $widget))->assertForbidden();
        $this->actingAs($user)->getJson(lazyRoute($widget, 'rows'))->assertForbidden();

        expect(ApiRequest::query()->count())->toBe(0);
    });

    it('reads for the demo account, as the data route does: a read, not a write', function () {
        config(['app.demo.email' => 'demo@example.test']);
        $user = lazyOwner(['email' => 'demo@example.test']);
        $widget = lazyRowsWidget($user);

        $this->actingAs($user)->getJson(route('widgets.data', $widget))->assertOk();
        $this->actingAs($user)->getJson(lazyRoute($widget, 'rows'))->assertOk()->assertJsonPath('status', 200);
    });

    it('serves a widget the rules neutralised as the data route does, and never its module', function () {
        $user = lazyOwner();
        $widget = lazyRowsWidget($user);
        $widget->forceFill(['compiled_js' => WidgetRules::InertModule, 'rules_version' => WidgetRules::VERSION - 1])->save();

        $this->actingAs($user)->getJson(route('widgets.data', $widget))->assertOk();
        $response = $this->actingAs($user)->getJson(lazyRoute($widget, 'rows'))->assertOk();

        expect($response->getContent())->not->toContain(WidgetRules::InertModule)
            ->and($widget->fresh()->rules_version)->toBe(WidgetRules::VERSION - 1);
    });
});

describe('the MCP preview', function () {
    it('hands the lazy calls read with the manifest\'s params apart, and flags a refused one', function () {
        $user = lazyOwner();
        $widget = WidgetDefinition::factory()->for($user)->reading([
            'accounts' => ['endpoint' => 'GET /accounts'],
            'rows' => ['endpoint' => 'GET /transactions', 'lazy' => true],
            'broken' => ['endpoint' => 'GET /analytics/aggregate', 'params' => ['group_by' => ['nonsense']], 'lazy' => true],
        ])->create();

        $payload = app(WidgetPreviewPayload::class)->for($user, $widget);

        expect($payload['data'])->toHaveKeys(['accounts'])->not->toHaveKeys(['rows', 'broken'])
            ->and((array) $payload['lazy_data'])->toHaveKeys(['rows'])->not->toHaveKeys(['accounts', 'broken'])
            ->and($payload['failures'])->toHaveCount(1)
            ->and($payload['failures'][0])->toMatchArray(['key' => 'broken', 'status' => 422, 'lazy' => true])
            ->and($payload['lazy_data_too_large'])->toBeFalse();
    });

    it('keeps the data and the lazy data under one cap together, leaving the lazy data out first', function () {
        // {"k":"…"} weighs 8 bytes around the text.
        $weighing = fn (int $bytes): array => ['k' => str_repeat('x', $bytes - 8)];
        $max = WidgetPreviewPayload::MaxDataBytes;

        expect(WidgetPreviewPayload::oversized($weighing(600_000), $weighing($max - 600_000)))->toBe(['data' => false, 'lazy_data' => false])
            ->and(WidgetPreviewPayload::oversized($weighing(600_000), $weighing($max - 600_000 + 1)))->toBe(['data' => false, 'lazy_data' => true])
            ->and(WidgetPreviewPayload::oversized($weighing($max), []))->toBe(['data' => false, 'lazy_data' => false])
            ->and(WidgetPreviewPayload::oversized($weighing($max), $weighing(10)))->toBe(['data' => false, 'lazy_data' => true])
            ->and(WidgetPreviewPayload::oversized($weighing($max + 1), $weighing(10)))->toBe(['data' => true, 'lazy_data' => true]);
    });

    it('reads the lazy calls under the same row budget as the rest of the preview', function () {
        config(['widgets.gateway.max_rows_per_resolution' => 3]);
        $user = lazyOwner();
        transactionsOn($user, '2026-10-01', '2026-10-02');
        $widget = WidgetDefinition::factory()->for($user)->reading([
            'all' => ['endpoint' => 'GET /transactions', 'params' => ['from' => '2026-01-01', 'to' => '2026-12-31'], 'paginate' => 'all'],
            'again' => ['endpoint' => 'GET /transactions', 'params' => ['from' => '2026-01-01', 'to' => '2026-12-30'], 'paginate' => 'all', 'lazy' => true],
        ])->create();

        $payload = app(WidgetPreviewPayload::class)->for($user, $widget);

        expect($payload['data']['all']['data'])->toHaveCount(2)
            ->and($payload['lazy_data']->again['data'])->toHaveCount(1)
            ->and($payload['lazy_data']->again['truncated'])->toBeTrue();
    });
});
