<?php

use App\Enums\AccountType;
use App\Enums\SystemWidget;
use App\Features\Forecast;
use App\Mcp\Servers\WhisperMoneyServer;
use App\Models\User;
use App\Models\UserSetting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Pennant\Feature;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function Pest\Laravel\withHeaders;

/*
 * The fork's own recurring model is retired: upstream's Forecast and the
 * Transactions page's "Recurring charges" panel replace it. No web route
 * reaches it any more. Upstream's panel lives under `forecast/recurring-charges`
 * and is not affected.
 */

it('routes none of the paths the retired Recurring page used to serve', function (string $method, string $uri) {
    // The same lookup finds a route that is still there.
    expect(Route::getRoutes()->match(Request::create('/dashboard', 'GET'))->getName())->toBe('dashboard');

    $matched = null;

    try {
        $matched = Route::getRoutes()->match(Request::create($uri, $method));
    } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
        // No route answers this method on this path.
    }

    expect($matched)->toBeNull();
})->with([
    'the page' => ['GET', '/recurring'],
    'renaming a series' => ['PATCH', '/recurring/01k0000000000000000000000'],
    'deleting a series' => ['DELETE', '/recurring/01k0000000000000000000000'],
    'asking for a rescan' => ['POST', '/recurring/detect'],
    'polling a rescan' => ['GET', '/recurring/detect/status/some-job'],
]);

it('serves the retired Recurring page as a 404 page to a signed-in user', function () {
    $user = User::factory()->onboarded()->create();

    $this->actingAs($user)->get('/recurring')->assertNotFound();
});

it('has no named route of the retired Recurring page left', function () {
    $names = collect(Route::getRoutes()->getRoutes())
        ->map(fn (RoutingRoute $route): string => (string) $route->getName())
        ->filter(fn (string $name): bool => str_starts_with($name, 'recurring.'))
        ->values()
        ->all();

    expect($names)->toBe([])
        ->and(Route::has('recurring.index'))->toBeFalse();
});

it('lists neither get_runway nor list_recurring_series in tools/list, with or without Forecast', function (bool $forecast) {
    $user = User::factory()->onboarded()->create();
    $forecast
        ? Feature::for($user)->activate(Forecast::class)
        : Feature::for($user)->deactivate(Forecast::class);

    $plain = $user->createToken('mcp', ['mcp:read'])->plainTextToken;
    app('auth')->forgetGuards();

    $names = array_column(withHeaders(['Authorization' => "Bearer {$plain}"])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertOk()
        ->json('result.tools'), 'name');

    expect($names)->toContain('get_cashflow')
        ->not->toContain('get_runway')
        ->not->toContain('list_recurring_series')
        ->and(in_array('get_forecast', $names, true))->toBe($forecast);
})->with(['without Forecast' => [false], 'with Forecast' => [true]]);

it('names neither retired tool, nor the runway, in the server instructions', function () {
    $instructions = (new ReflectionClass(WhisperMoneyServer::class))->getAttributes(Instructions::class)[0]->getArguments()[0];

    expect($instructions)->not->toContain('get_runway')
        ->not->toContain('list_recurring_series')
        ->not->toContain('runway');
});

it('refuses the retired recurring email switches like any unknown notification key', function (string $key) {
    $user = User::factory()->onboarded()->create();

    $this->actingAs($user)
        ->patch(route('notifications.update'), ['notifications' => [$key => true]])
        ->assertSessionHasErrors('notifications');

    expect(UserSetting::query()->where('user_id', $user->id)->exists())->toBeFalse();
})->with(['upcoming_recurring', 'runway_shortfall', 'price_changes']);

it('offers no recurring email switch on the notifications page', function () {
    $user = User::factory()->onboarded()->create();

    $this->actingAs($user)->get(route('notifications.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('settings/notifications')
            ->has('notifyOnBankTransactionsSynced')
            ->missing('notifyUpcomingRecurring')
            ->missing('notifyRunwayShortfall')
            ->missing('notifyPriceChanges'));
});

it('registers and schedules no recurring:* command', function () {
    $registered = collect(array_keys(Artisan::all()))
        ->filter(fn (string $name): bool => str_starts_with($name, 'recurring:'))
        ->values()
        ->all();

    $commands = collect(app(Schedule::class)->events())
        ->map(fn (Event $event): string => (string) $event->command);
    $scheduled = $commands
        ->filter(fn (string $command): bool => str_contains($command, 'recurring:'))
        ->values()
        ->all();

    // The calendar did load: the forecast refresh is on it.
    expect($commands->contains(fn (string $command): bool => str_contains($command, 'forecast:refresh')))->toBeTrue()
        ->and($registered)->toBe([])
        ->and($scheduled)->toBe([])
        ->and(Artisan::all())->toHaveKey('forecast:refresh');
});

it('no longer knows the RecurringTransactions flag', function () {
    // By file, not through `feature:enable`: that command asks class_exists(),
    // and an optimised autoloader's class map can still list a deleted class.
    expect(file_exists(app_path('Features/RecurringTransactions.php')))->toBeFalse()
        ->and(file_exists(app_path('Features/Forecast.php')))->toBeTrue()
        ->and(DB::table('features')->where('name', 'App\Features\RecurringTransactions')->exists())->toBeFalse();
});

it('draws the dashboard with no net worth projection', function () {
    $user = User::factory()->onboarded()->create();

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('dashboard')
            ->missing('netWorthProjection')
            ->loadDeferredProps('dashboard', fn (AssertableInertia $reload) => $reload
                ->has('netWorthEvolution')
                ->missing('netWorthProjection')));

    expect(SystemWidget::tryFrom('net-worth-projection'))->toBeNull()
        ->and(SystemWidget::tryFrom('net-worth'))->toBe(SystemWidget::NetWorth);
});

it('keeps none of the projection services, their settings or the spendable-cash account test', function (string $path) {
    // By file, not class_exists(): an optimised autoloader's class map can still list a deleted class.
    expect(file_exists(base_path($path)))->toBeFalse()
        ->and(file_exists(app_path('Services/BalanceLookup.php')))->toBeTrue()
        ->and(method_exists(AccountType::class, 'holdsSpendableCash'))->toBeFalse()
        ->and(method_exists(AccountType::class, 'countsInNetWorth'))->toBeTrue()
        ->and(config('recurring'))->toBeNull();
})->with([
    'app/Services/NetWorth/ProjectNetWorth.php',
    'app/Services/Recurring/ProjectCashflow.php',
    'app/Services/Recurring/EstimateDiscretionarySpending.php',
    'app/Support/Statistics.php',
    'config/recurring.php',
]);

it('keeps neither the recurring models, their factory nor their enums', function (string $path) {
    // By file, as above.
    expect(file_exists(base_path($path)))->toBeFalse()
        ->and(file_exists(app_path('Models/Transaction.php')))->toBeTrue();
})->with([
    'app/Models/RecurringSeries.php',
    'app/Models/RecurringSeriesTransaction.php',
    'database/factories/RecurringSeriesFactory.php',
    'app/Enums/RecurringCadence.php',
    'app/Enums/RecurringSeriesStatus.php',
    'app/Enums/RecurringSeriesUserState.php',
]);

it('keeps neither the tables nor the columns of the retired model', function (string $table, ?string $column, string $kept) {
    // The same lookup finds what is still there.
    expect($column === null ? Schema::hasTable($kept) : Schema::hasColumn($table, $kept))->toBeTrue()
        ->and($column === null ? Schema::hasTable($table) : Schema::hasColumn($table, $column))->toBeFalse();
})->with([
    'the series table' => ['recurring_series', null, 'forecast_items'],
    'the table linking series and transactions' => ['recurring_series_transaction', null, 'transactions'],
    'the upcoming charges email switch' => ['user_settings', 'notify_upcoming_recurring', 'forecast_notify_email'],
    'the shortfall email switch' => ['user_settings', 'notify_runway_shortfall', 'forecast_notify_email'],
    'the day the last shortfall email named' => ['user_settings', 'runway_alerted_low_on', 'forecast_notify_email'],
    'the price changes email switch' => ['user_settings', 'notify_price_changes', 'forecast_notify_email'],
    'the bank spellings' => ['users', 'bank_aliases', 'name'],
]);

it('ignores the bank spellings an old profile form still sends', function () {
    // The column is gone: a request that still carries the field must save
    // the rest of the form rather than fail on it.
    $user = User::factory()->onboarded()->create();

    $this->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => $user->email,
            'currency_code' => 'EUR',
            'bank_aliases' => ['NEW SPELLING'],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('account.edit'));

    expect($user->refresh()->name)->toBe('Test User');
});

it('sends neither the bank spellings nor the retired email switches to the browser', function () {
    $user = User::factory()->onboarded()->create();
    UserSetting::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->get(route('profile.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/account')
            ->where('auth.user.id', $user->id)
            ->missing('auth.user.bank_aliases')
            // The shared props load the user's settings row, so it travels with auth.user.
            ->where('auth.user.setting.chart_color_scheme', 'colorful')
            ->missing('auth.user.setting.notify_upcoming_recurring')
            ->missing('auth.user.setting.notify_runway_shortfall')
            ->missing('auth.user.setting.runway_alerted_low_on')
            ->missing('auth.user.setting.notify_price_changes'));
});
