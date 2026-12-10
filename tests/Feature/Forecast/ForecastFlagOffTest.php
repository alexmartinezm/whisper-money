<?php

use App\Enums\AccountType;
use App\Features\Forecast;
use App\Features\RecurringChargesInTransactions;
use App\Jobs\MatchTransactionsToForecast;
use App\Listeners\MatchTransactionToForecast;
use App\Mcp\Servers\WhisperMoneyServer;
use App\Mcp\Tools\Concerns\GuardsForecast;
use App\Mcp\Tools\Concerns\PresentsForecast;
use App\Mcp\Tools\GetForecast;
use App\Models\Account;
use App\Models\ForecastAccountSetting;
use App\Models\ForecastAlert;
use App\Models\ForecastDismissal;
use App\Models\ForecastEstimateAdjustment;
use App\Models\ForecastExcludedTransaction;
use App\Models\ForecastItem;
use App\Models\ForecastItemOverride;
use App\Models\ForecastItemVersion;
use App\Models\ForecastMatch;
use App\Models\ForecastRecurringDrop;
use App\Models\ForecastRecurringKind;
use App\Models\ForecastRecurringView;
use App\Models\ForecastReviewCompletion;
use App\Models\ForecastSnapshot;
use App\Models\ForecastTransferAdjustment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Forecast\ForecastAudience;
use App\Services\Forecast\RecurringCharges;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Pennant\Feature;
use Laravel\Pennant\Middleware\EnsureFeaturesAreActive;
use Tests\Support\FullImportFixtures as Fixtures;

use function Pest\Laravel\withHeaders;

/*
 * The forecast ships dark: with the `Forecast` flag off, none of its
 * listeners, jobs or the hourly command does anything or stores anything,
 * and they resolve the flag only for a user who has a forecast line (only
 * the forecast's own routes create one, and they answer 404 without the
 * flag). The shared `features.forecast` prop is the exception:
 * like every flag the frontend reads, it resolves the flag (stored off) on a
 * signed-in page load. Each case is set up so that, with the flag on,
 * something would happen: a rent line the payment would pay.
 */

/**
 * A user with a checking account and, unless told otherwise, a monthly rent
 * line on it that an `ALQUILER` payment of 900 EUR pays.
 *
 * @return array{0: User, 1: Account}
 */
function forecastFlagOffOwner(bool $withLine = true): array
{
    $user = User::factory()->create(['timezone' => 'Europe/Madrid']);
    $account = Account::factory()->create(['user_id' => $user->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR']);

    if ($withLine) {
        ForecastItem::factory()->amount(-90000)->create([
            'user_id' => $user->id,
            'account_id' => $account->id,
            'anchor_date' => '2026-01-01',
            'date_window_days' => 3,
            'amount_tolerance' => 500,
        ]);
    }

    return [$user, $account];
}

function forecastFlagOffListenerQueued(): int
{
    return Queue::pushed(CallQueuedListener::class)
        ->filter(fn (CallQueuedListener $job): bool => $job->class === MatchTransactionToForecast::class)
        ->count();
}

function forecastFlagRowsFor(User $user): int
{
    return DB::table('features')
        ->where('name', Forecast::class)
        ->where('scope', User::class.'|'.$user->id)
        ->count();
}

/**
 * The forecast's routes: named forecast.*, or under /forecast, so one left
 * without a name does not slip past the checks below.
 *
 * @return Collection<int, Illuminate\Routing\Route>
 */
function forecastFlagOffRoutes(): Collection
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (Illuminate\Routing\Route $route): bool => str_starts_with((string) $route->getName(), 'forecast.')
            || $route->uri() === 'forecast'
            || str_starts_with($route->uri(), 'forecast/'))
        ->values();
}

/**
 * Every forecast row a write could leave behind.
 *
 * @return array<string, mixed>
 */
function forecastFlagOffWrites(): array
{
    return [
        'items' => ForecastItem::query()->orderBy('id')->get(['id', 'anchor_date', 'frequency', 'ends_on', 'archived_at'])->toArray(),
        'versions' => ForecastItemVersion::query()->count(),
        'overrides' => ForecastItemOverride::query()->count(),
        'adjustments' => ForecastEstimateAdjustment::query()->count(),
        'transfer adjustments' => ForecastTransferAdjustment::query()->count(),
        'settings' => ForecastAccountSetting::query()->count(),
        'exclusions' => ForecastExcludedTransaction::query()->count(),
        'snapshots' => ForecastSnapshot::query()->count(),
        'matches' => ForecastMatch::query()->count(),
        'alerts' => ForecastAlert::query()->orderBy('id')->get(['id', 'snoozed_until', 'resolved_at'])->toArray(),
        'dismissals' => ForecastDismissal::query()->count(),
        'drops' => ForecastRecurringDrop::query()->orderBy('id')->get(['id', 'reduction'])->toArray(),
        'recurring kinds' => ForecastRecurringKind::query()->orderBy('id')->get(['id', 'kind', 'source'])->toArray(),
        'recurring views' => ForecastRecurringView::query()->orderBy('id')->get(['id', 'charge_key', 'seen_at'])->toArray(),
        'review completions' => ForecastReviewCompletion::query()->orderBy('id')->get(['id', 'completed_at'])->toArray(),
    ];
}

beforeEach(function () {
    config(['full_import.enabled' => true]);
    $this->travelTo('2026-11-10 12:00:00');
});

describe('the transaction listener', function () {
    it('queues nothing and stores no flag value for a user with neither the flag nor a line', function () {
        [$user, $account] = forecastFlagOffOwner(withLine: false);
        Queue::fake();

        $payment = forecastCharge($account, '2026-11-01', -90000, 'ALQUILER');
        $payment->update(['amount' => -90100]);

        expect(forecastFlagOffListenerQueued())->toBe(0)
            ->and(forecastFlagRowsFor($user))->toBe(0)
            ->and(DB::table('features')->count())->toBe(0);
    });

    it('matches nothing for a user with a line the payment pays but no flag', function () {
        [, $account] = forecastFlagOffOwner();

        // The queue runs in line here: a queued listener would match it.
        forecastCharge($account, '2026-11-01', -90000, 'ALQUILER');

        expect(ForecastMatch::query()->count())->toBe(0);
    });
});

describe('the unmatching listener, which runs for everyone', function () {
    it('deletes a transaction that never had a match with one bounded delete and writes nothing else', function () {
        [$user, $account] = forecastFlagOffOwner(withLine: false);
        $payment = forecastCharge($account, '2026-11-01', -90000, 'ALQUILER');
        // Someone else's match, which the delete must not reach.
        [$other, $otherAccount] = forecastFlagOffOwner();
        Feature::for($other)->activate(Forecast::class);
        $otherPayment = forecastCharge($otherAccount, '2026-11-01', -90000, 'ALQUILER');
        expect(ForecastMatch::query()->where('transaction_id', $otherPayment->id)->exists())->toBeTrue();

        $forecastQueries = [];
        DB::listen(function (QueryExecuted $query) use (&$forecastQueries): void {
            if (str_contains($query->sql, 'forecast_')) {
                $forecastQueries[] = $query;
            }
        });

        $payment->delete();

        expect($payment->fresh()->trashed())->toBeTrue()
            ->and($forecastQueries)->toHaveCount(1)
            ->and($forecastQueries[0]->sql)->toStartWith('delete from `forecast_matches`')
            ->and($forecastQueries[0]->bindings)->toBe([$payment->id])
            ->and(ForecastMatch::query()->where('transaction_id', $otherPayment->id)->exists())->toBeTrue()
            ->and(forecastFlagRowsFor($user))->toBe(0);
    });
});

describe('the import', function () {
    it('dispatches no forecast job and turns nothing on for an owner without a line', function () {
        [$user, $account] = forecastFlagOffOwner(withLine: false);
        Queue::fake([MatchTransactionsToForecast::class, CallQueuedListener::class]);

        Fixtures::run($this, $user, Fixtures::plan([['key' => 'a0', 'action' => 'map', 'target_account_id' => $account->id]]), [
            Fixtures::row('a0', '2026-11-01', -90000, 'ALQUILER NOVIEMBRE'),
        ]);

        // The import's requests go through the shared props, which may store
        // the flag off for the owner: what matters is that nothing turns it on.
        Queue::assertNotPushed(MatchTransactionsToForecast::class);
        expect(DB::table('features')->where('name', Forecast::class)->where('value', '!=', 'false')->count())->toBe(0)
            ->and(Feature::for($user)->active(Forecast::class))->toBeFalse();
    });

    it('dispatches the forecast job once the owner has the flag (the case above is not vacuous)', function () {
        [$user, $account] = forecastFlagOffOwner();
        Feature::for($user)->activate(Forecast::class);
        Queue::fake([MatchTransactionsToForecast::class, CallQueuedListener::class]);

        Fixtures::run($this, $user, Fixtures::plan([['key' => 'a0', 'action' => 'map', 'target_account_id' => $account->id]]), [
            Fixtures::row('a0', '2026-11-01', -90000, 'ALQUILER NOVIEMBRE'),
        ]);

        Queue::assertPushed(MatchTransactionsToForecast::class, 1);
    });
});

describe('the bulk matching job', function () {
    it('matches nothing and stores no flag value for owners without the flag, however it is handed the rows', function () {
        [$withLine, $account] = forecastFlagOffOwner();
        [$withoutLine, $bare] = forecastFlagOffOwner(withLine: false);
        $payments = Transaction::withoutEvents(fn () => [
            forecastCharge($account, '2026-11-01', -90000, 'ALQUILER'),
            forecastCharge($bare, '2026-11-01', -90000, 'ALQUILER'),
        ]);

        MatchTransactionsToForecast::dispatchSync(array_map(fn (Transaction $payment): string => $payment->id, $payments));

        expect(ForecastMatch::query()->count())->toBe(0)
            ->and(forecastFlagRowsFor($withoutLine))->toBe(0);

        Feature::for($withLine)->activate(Forecast::class);
        MatchTransactionsToForecast::dispatchSync(array_map(fn (Transaction $payment): string => $payment->id, $payments));

        expect(ForecastMatch::query()->pluck('transaction_id')->all())->toBe([$payments[0]->id]);
    });

    it('does not fail on a transaction that is gone by the time it runs', function () {
        [$user, $account] = forecastFlagOffOwner();
        Feature::for($user)->activate(Forecast::class);
        $payment = Transaction::withoutEvents(fn () => forecastCharge($account, '2026-11-01', -90000, 'ALQUILER'));
        $gone = Transaction::withoutEvents(fn () => forecastCharge($account, '2026-11-02', -1500, 'CAFE'));
        Transaction::withoutEvents(fn () => $gone->forceDelete());

        MatchTransactionsToForecast::dispatchSync([$payment->id, $gone->id, 'not-a-transaction']);

        expect(ForecastMatch::query()->pluck('transaction_id')->all())->toBe([$payment->id]);
    });
});

describe('forecast:refresh', function () {
    it('reads nobody, freezes nothing and resolves the flag for nobody when no one has it', function () {
        [, $account] = forecastFlagOffOwner();
        Transaction::withoutEvents(fn () => forecastCharge($account, '2026-11-01', -90000, 'ALQUILER'));

        $this->artisan('forecast:refresh')
            ->expectsOutputToContain('Refreshed the forecast of 0 users (0 with a failed step)')
            ->assertSuccessful();

        expect(ForecastSnapshot::query()->count())->toBe(0)
            ->and(ForecastMatch::query()->count())->toBe(0)
            ->and(ForecastAlert::query()->count())->toBe(0)
            ->and(DB::table('features')->count())->toBe(0);
    });

    it('leaves every other user untouched while it refreshes the one with the flag', function () {
        [$flagged, $flaggedAccount] = forecastFlagOffOwner();
        [$other, $otherAccount] = forecastFlagOffOwner();
        Feature::for($flagged)->activate(Forecast::class);
        $flaggedPayment = Transaction::withoutEvents(fn () => forecastCharge($flaggedAccount, '2026-11-01', -90000, 'ALQUILER'));
        Transaction::withoutEvents(fn () => forecastCharge($otherAccount, '2026-11-01', -90000, 'ALQUILER'));

        $this->artisan('forecast:refresh')
            ->expectsOutputToContain('Refreshed the forecast of 1 users')
            ->assertSuccessful();

        expect(ForecastSnapshot::query()->pluck('user_id')->all())->toBe([$flagged->id])
            ->and(ForecastMatch::query()->pluck('transaction_id')->all())->toBe([$flaggedPayment->id])
            // The rent leaves both accounts short: only the flagged user's alerts are stored.
            ->and(ForecastAlert::query()->distinct()->pluck('user_id')->all())->toBe([$flagged->id])
            ->and(forecastFlagRowsFor($other))->toBe(0);
    });
});

describe('the weekly count of new suggestions in forecast:refresh', function () {
    it('counts nothing, caches nothing and resolves the flag for nobody without it, at the weekly hour', function () {
        [$user, $account] = forecastFlagOffOwner();
        // Without events the matching listener stays out of it, and nothing fills the space in: name it.
        // Since #1432 only yearly payments are suggested: a home insurance every June.
        Transaction::withoutEvents(function () use ($account): void {
            forecastCharge($account, '2025-06-10', -32000, 'MAPFRE SEGURO HOGAR POLIZA', attributes: ['space_id' => $account->space_id]);
            forecastCharge($account, '2026-06-08', -34500, 'MAPFRE SEGURO HOGAR POLIZA', attributes: ['space_id' => $account->space_id]);
        });
        $key = "forecast:new-yearly-suggestions:{$user->id}:{$user->activeSpace()->id}";
        // Monday 06:10 in Madrid: the run where the weekly steps go.
        $this->travelTo('2026-11-30 05:10:00');

        $this->artisan('forecast:refresh')
            ->expectsOutputToContain('Refreshed the forecast of 0 users')
            ->assertSuccessful();

        expect(Cache::has($key))->toBeFalse()
            ->and(forecastFlagRowsFor($user))->toBe(0);

        // With the flag the same run counts and keeps the count: the case is not vacuous.
        Feature::for($user)->activate(Forecast::class);
        $this->artisan('forecast:refresh')->assertSuccessful();

        expect(Cache::get($key))->toBe(1);
    });
});

/*
 * forecast:backtest is an operator's tool, run by hand for one named user
 * and never scheduled: it shows nothing to any user, so it does not ask the
 * flag, and it only reads (sync adaptation).
 */
describe('forecast:backtest', function () {
    it('reads the flag for nobody and writes nothing, whoever it is run for', function () {
        // A user the backtest measures: the forecast is built for them at the cut-off.
        $user = backtestAdaptationUser();
        $before = forecastFlagOffWrites();

        $this->artisan('forecast:backtest', ['user' => $user->email, '--cutoffs' => 1, '--min-users' => 1, '--min-count' => 1])
            ->expectsOutputToContain('Eligible users: 1')
            ->expectsOutputToContain('Spaces measured: 1 of 1')
            ->assertSuccessful();

        expect(forecastFlagOffWrites())->toBe($before)
            ->and(DB::table('features')->count())->toBe(0);
    });
});

describe('the shared props', function () {
    it('share the flag as off and keep the import entry to Settings pages', function () {
        $user = User::factory()->create(['onboarded_at' => now()->subDays(3), 'locale' => 'en']);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('features.forecast', false)
                ->where('features.fullImportSettings', false));

        // The first page load stores exactly one value for the flag: off.
        expect(DB::table('features')
            ->where('name', Forecast::class)
            ->where('scope', User::class.'|'.$user->id)
            ->pluck('value')
            ->all())->toBe(['false']);

        $this->get(route('account.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('features.fullImportSettings', true));

        Feature::for($user)->activate(Forecast::class);

        $this->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('features.forecast', true)
                ->where('features.fullImportSettings', true));
    });
});

/**
 * The SQL of every query a request runs.
 *
 * @return list<string>
 */
function forecastFlagOffQueriesOf(Closure $request): array
{
    // A new request reads the flags afresh, as in production.
    Feature::flushCache();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $request();

    return $queries;
}

describe('the dashboard and Cashflow cards', function () {
    it('are not sent and read no forecast table without the flag, even with an open alert left from when it was on', function () {
        [$user, $account] = forecastFlagOffOwner();
        $user->forceFill(['onboarded_at' => now()->subDays(3), 'currency_code' => 'EUR'])->save();
        Feature::for($user)->activate(Forecast::class);
        ForecastAlert::factory()->create(['user_id' => $user->id, 'account_id' => $account->id, 'month' => '2027-04-01']);
        Feature::for($user)->deactivate(Forecast::class);

        $queries = forecastFlagOffQueriesOf(function () use ($user): void {
            $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
                ->missing('forecastAlert')
                ->loadDeferredProps('dashboard', fn (Assert $reload) => $reload->missing('forecastAlert')));

            $cashflow = $this->actingAs($user)->get(route('cashflow'))->assertOk()->assertInertia(fn (Assert $page) => $page
                ->missing('forecastRestOfMonth'));

            expect(collect($cashflow->viewData('page')['deferredProps'] ?? [])->flatten()->all())->not->toContain('forecastRestOfMonth');
        });

        expect(array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'forecast_'))))->toBe([]);
    });

    it('cost no read of the flags beyond the one the shared props make, with the flag or without', function (bool $flagOn) {
        [$user, $account] = forecastFlagOffOwner();
        $user->forceFill(['onboarded_at' => now()->subDays(3), 'currency_code' => 'EUR'])->save();
        ForecastAlert::factory()->create(['user_id' => $user->id, 'account_id' => $account->id, 'month' => '2027-04-01']);
        Feature::for($user)->{$flagOn ? 'activate' : 'deactivate'}(Forecast::class);
        $flagReads = fn (array $queries): int => count(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, '`features`')));

        foreach (['dashboard', 'cashflow'] as $page) {
            $queries = forecastFlagOffQueriesOf(fn () => $this->actingAs($user)->get(route($page))->assertOk());

            expect($flagReads($queries))->toBe(1, "{$page} read the flags more than once")
                // With the flag the dashboard reads its stored alert: the page is the one that would pay.
                ->and(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'forecast_alerts')))->toBe($flagOn && $page === 'dashboard');
        }
    })->with(['without the flag' => false, 'with the flag' => true]);
});

describe('the forecast page', function () {
    it('answers 404 and builds, stores and turns on nothing for a user with a line but no flag', function () {
        [$user, $account] = forecastFlagOffOwner();
        // In the account's currency, so the all-accounts view needs no exchange rate.
        $user->forceFill(['onboarded_at' => now()->subDays(3), 'currency_code' => 'EUR'])->save();
        Transaction::withoutEvents(fn () => forecastCharge($account, '2026-11-01', -90000, 'ALQUILER'));

        $this->actingAs($user)->get(route('forecast.index'))->assertNotFound();
        $this->actingAs($user)->get(route('forecast.index', ['account' => $account->id, 'horizon' => 6]))->assertNotFound();
        $this->actingAs($user)->get(route('forecast.index', ['account' => 'all']))->assertNotFound();

        expect(ForecastSnapshot::query()->count())->toBe(0)
            ->and(ForecastMatch::query()->count())->toBe(0)
            ->and(ForecastAlert::query()->count())->toBe(0)
            ->and(DB::table('features')->where('name', Forecast::class)->where('value', '!=', 'false')->count())->toBe(0);

        // With the flag the same request opens the page: the 404 is the flag's.
        Feature::for($user)->activate(Forecast::class);
        $this->actingAs($user)->get(route('forecast.index'))->assertOk();
        $this->actingAs($user)->get(route('forecast.index', ['account' => 'all']))->assertOk();
    });
});

describe('every forecast route', function () {
    it('is behind the flag, so a new one without it fails here', function () {
        $forecast = EnsureFeaturesAreActive::using(Forecast::class);
        // Classifying a recurring charge, opening one and marking charges
        // seen are the Transactions page panel's, behind its own flag alone
        // (upstream #1458, #1459, #1460): the Forecast flag does not open
        // them (RecurringChargesInTransactionsFlagOffTest).
        $panel = EnsureFeaturesAreActive::using(RecurringChargesInTransactions::class);

        expect(forecastFlagOffRoutes()->mapWithKeys(fn (Illuminate\Routing\Route $route): array => [
            $route->getName() => collect([$forecast, $panel])->first(fn (string $gate): bool => in_array($gate, $route->gatherMiddleware(), true)),
        ])->sortKeys()->all())->toBe([
            'forecast.accounts.update' => $forecast,
            'forecast.alerts.snooze' => $forecast,
            'forecast.estimates.store' => $forecast,
            'forecast.index' => $forecast,
            'forecast.items.destroy' => $forecast,
            'forecast.items.drift' => $forecast,
            'forecast.items.store' => $forecast,
            'forecast.items.update' => $forecast,
            'forecast.recurring-charges.kinds.update' => $panel,
            'forecast.recurring-charges.show' => $panel,
            'forecast.recurring-charges.views.store' => $panel,
            'forecast.review.store' => $forecast,
            'forecast.spikes.store' => $forecast,
            'forecast.start-over' => $forecast,
            'forecast.transfers.destroy' => $forecast,
            'forecast.transfers.store' => $forecast,
        ]);
    });

    it('opens classifying a recurring charge with the panel\'s flag, whatever the Forecast flag says', function (bool $forecast, bool $panel) {
        $user = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'paywall_seen_at' => now()]);
        recurringChargesHistory($user);
        $key = app(RecurringCharges::class)->for($user, $user->activeSpace()->id)[0]->key;
        Feature::for($user)->{$forecast ? 'activate' : 'deactivate'}(Forecast::class);
        Feature::for($user)->{$panel ? 'activate' : 'deactivate'}(RecurringChargesInTransactions::class);
        $before = forecastFlagOffWrites();

        $status = $this->actingAs($user)->put(route('forecast.recurring-charges.kinds.update'), ['key' => $key, 'kind' => 'fixed'])->status();

        expect($status)->toBe($panel ? 302 : 404);

        if ($panel) {
            expect(ForecastRecurringKind::query()->sole()->charge_key)->toBe($key);
        } else {
            expect(forecastFlagOffWrites())->toBe($before);
        }
    })->with([
        'Forecast on, the panel\'s flag off' => [true, false],
        'Forecast off, the panel\'s flag on' => [false, true],
        'both on' => [true, true],
    ]);

    it('answers 404 and writes nothing for a user with a line but no flag, with a body that would write', function () {
        [$user, $account] = forecastFlagOffOwner();
        $user->forceFill(['onboarded_at' => now()->subDays(3)])->save();
        $charge = Transaction::withoutEvents(fn () => forecastCharge($account, '2026-11-01', -90000, 'ALQUILER', attributes: ['space_id' => $account->space_id]));
        // An open alert, as one left from when the flag was on would be.
        $alert = ForecastAlert::factory()->create(['user_id' => $user->id, 'account_id' => $account->id, 'month' => '2027-04-01']);
        $bindings = ['item' => ForecastItem::query()->sole(), 'transaction' => $charge, 'account' => $account, 'alert' => $alert];
        // One body every write takes: each would store something with the flag on.
        $body = [
            'type' => 'expense', 'name' => 'Gifts', 'account_id' => $account->id, 'amount' => 100, 'date' => '2026-12-15',
            'frequency' => 'once', 'month' => '2026-12', 'scope' => 'from_here', 'occurrence_date' => '2026-12-01',
            // The side of an "Other spending" estimate, which has no category.
            'kind' => 'expense',
            'answer' => 'one_off', 'minimum_balance' => 1,
            // The review's answers: a yearly payment typed in.
            'annual' => [], 'dismissed' => [],
            'manual' => [['name' => 'IBI', 'amount' => -48000, 'month' => 4, 'accountId' => $account->id, 'frequency' => 'yearly']],
        ];
        $send = function (bool $flagOn) use ($user, $bindings, $body): void {
            // Stopping the line, then starting over (which deletes every
            // forecast row), go last, so the other writes still find theirs.
            $last = fn (Illuminate\Routing\Route $route): int => match (true) {
                $route->getName() === 'forecast.start-over' => 2,
                in_array('DELETE', $route->methods(), true) => 1,
                default => 0,
            };
            // The Forecast flag's routes: the panel's three answer to its own
            // flag (the case above and RecurringChargesInTransactionsFlagOffTest).
            $routes = forecastFlagOffRoutes()->filter(fn (Illuminate\Routing\Route $route): bool => in_array(EnsureFeaturesAreActive::using(Forecast::class), $route->gatherMiddleware(), true));

            foreach ($routes->sortBy($last) as $route) {
                $parameters = collect($route->parameterNames())->mapWithKeys(function (string $name) use ($bindings, $route): array {
                    expect(array_key_exists($name, $bindings))->toBeTrue("No fixture for {{$name}} of {$route->getName()}: add one.");

                    return [$name => $bindings[$name]];
                })->all();

                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $status = $this->actingAs($user)->json($method, route($route->getName(), $parameters), $body)->status();

                    // Never a server error either way: a 500 would read as "not a 404".
                    expect($status)->toBeLessThan(500, "{$method} {$route->uri()} answered {$status}");
                    expect($status === 404)->toBe(! $flagOn, "{$method} {$route->uri()} answered {$status}");
                }
            }
        };
        $before = forecastFlagOffWrites();

        $send(false);

        expect(forecastFlagOffWrites())->toBe($before)
            ->and(DB::table('features')->where('name', Forecast::class)->where('value', '!=', 'false')->count())->toBe(0);

        // With the flag the same requests reach the endpoints and write: the 404s are the flag's.
        Feature::for($user)->activate(Forecast::class);
        $send(true);

        expect(forecastFlagOffWrites())->not->toBe($before);
    });

    it('answers 404 and writes nothing for a usual transfer the forecast would learn, stopped or put back, without the flag', function () {
        // The fork's own routes (sync adaptation, see TransferAdjustments): the body above names no transfer.
        [$user, $account] = forecastFlagOffOwner(withLine: false);
        $user->forceFill(['onboarded_at' => now()->subDays(3)])->save();
        $savings = Account::factory()->create(['user_id' => $user->id, 'type' => AccountType::Savings, 'currency_code' => 'EUR']);

        foreach (['2026-08-20', '2026-09-20', '2026-10-20'] as $date) {
            Transaction::withoutEvents(function () use ($account, $savings, $date): void {
                // Without model events nothing fills the space in: name it.
                forecastCharge($account, $date, -30000, 'TO SAVINGS', attributes: ['space_id' => $account->space_id]);
                forecastCharge($savings, $date, 30000, 'FROM CHECKING', attributes: ['space_id' => $savings->space_id]);
            });
        }

        $body = ['from_account_id' => $account->id, 'to_account_id' => $savings->id, 'month' => '2026-11', 'scope' => 'from_here', 'amount' => 0];
        $before = forecastFlagOffWrites();

        $this->actingAs($user)->post(route('forecast.transfers.store'), $body)->assertNotFound();
        $this->actingAs($user)->delete(route('forecast.transfers.destroy'), $body)->assertNotFound();

        expect(forecastFlagOffWrites())->toBe($before)
            ->and(DB::table('features')->where('name', Forecast::class)->where('value', '!=', 'false')->count())->toBe(0);

        // With the flag the same requests stop the transfer and put it back: the 404s are the flag's.
        Feature::for($user)->activate(Forecast::class);
        $this->actingAs($user)->post(route('forecast.transfers.store'), $body)->assertRedirect()->assertSessionHasNoErrors();

        expect(ForecastTransferAdjustment::query()->sole()->user_id)->toBe($user->id);

        $this->actingAs($user)->delete(route('forecast.transfers.destroy'), $body)->assertRedirect()->assertSessionHasNoErrors();

        expect(ForecastTransferAdjustment::query()->count())->toBe(0);
    });
});

describe('the audience', function () {
    it('finds a user the flag was turned on for with feature:enable, and loses them with feature:disable', function () {
        [$user] = forecastFlagOffOwner();
        forecastFlagOffOwner();

        expect(app(ForecastAudience::class)->users()->all())->toBe([]);

        $this->artisan('feature:enable', ['feature' => 'Forecast', 'target' => $user->email])->assertSuccessful();

        expect(app(ForecastAudience::class)->users()->map->id->values()->all())->toBe([$user->id]);

        $this->artisan('feature:disable', ['feature' => 'Forecast', 'target' => $user->email])->assertSuccessful();

        expect(app(ForecastAudience::class)->users()->all())->toBe([]);
    });
});

/**
 * The names tools/list serves $user over the real endpoint.
 *
 * @return list<string>
 */
function forecastFlagOffListedTools(User $user): array
{
    $plain = $user->createToken('mcp', ['mcp:read'])->plainTextToken;
    app('auth')->forgetGuards();

    return array_column(withHeaders(['Authorization' => "Bearer {$plain}"])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertOk()
        ->json('result.tools'), 'name');
}

describe('the MCP tool', function () {
    it('is the only forecast tool, and it is behind the flag, so a new one without it fails here', function () {
        $forecastTools = collect((new ReflectionClass(WhisperMoneyServer::class))->getDefaultProperties()['tools'])
            ->filter(fn (string $tool): bool => str_contains(class_basename($tool), 'Forecast')
                || in_array(PresentsForecast::class, class_uses_recursive($tool), true))
            ->values();

        expect($forecastTools->all())->toBe([GetForecast::class]);
        $forecastTools->each(fn (string $tool) => expect(class_uses_recursive($tool))->toContain(GuardsForecast::class));
    });

    it('is neither listed nor run, and reads no forecast table, without the flag', function () {
        [$user] = forecastFlagOffOwner();
        // In the account's currency, so the all-accounts total needs no exchange rate.
        $user->forceFill(['currency_code' => 'EUR'])->save();

        $queries = forecastFlagOffQueriesOf(function () use ($user): void {
            expect(forecastFlagOffListedTools($user))->not->toContain('get_forecast')->toContain('get_cashflow');

            WhisperMoneyServer::actingAs($user)->tool(GetForecast::class)
                ->assertHasErrors(['Tool [get_forecast] not found.']);

            // Reached anyway, the tool refuses before reading anything.
            $this->actingAs($user);
            $response = app(GetForecast::class)->handle(new McpRequest);

            expect($response->isError())->toBeTrue()
                ->and((string) $response->content())->toBe('The forecast is not enabled for this account.');
        });

        expect(array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'forecast_'))))->toBe([])
            ->and(DB::table('features')->where('name', Forecast::class)->where('value', '!=', 'false')->count())->toBe(0);

        // With the flag the same user gets it: the gate is the flag's.
        Feature::for($user)->activate(Forecast::class);

        expect(forecastFlagOffListedTools($user))->toContain('get_forecast');
        WhisperMoneyServer::actingAs($user)->tool(GetForecast::class)->assertOk()->assertHasNoErrors();
    });
});
