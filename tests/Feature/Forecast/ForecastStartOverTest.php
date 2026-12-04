<?php

use App\Enums\RecurringChargeKind;
use App\Enums\RecurringChargeKindSource;
use App\Features\Forecast;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\Budget;
use App\Models\Category;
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
use App\Models\Space;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Pennant\Feature;

beforeEach(function () {
    $this->travelTo('2026-11-26 12:00:00');

    $this->user = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'paywall_seen_at' => now()]);
    Feature::for($this->user)->activate(Forecast::class);
    $this->spaceId = $this->user->activeSpace()->id;
});

/**
 * One row of every forecast table for `$user` in `$spaceId`, and the alert
 * among them. This fork has no bell, so no notification row (sync adaptation).
 */
function seedForecastRows(User $user, string $spaceId): ForecastAlert
{
    $account = Account::factory()->create(['user_id' => $user->id, 'space_id' => $spaceId, 'currency_code' => 'EUR']);
    $item = ForecastItem::factory()->create(['user_id' => $user->id, 'space_id' => $spaceId, 'account_id' => $account->id]);
    $archived = ForecastItem::factory()->create(['user_id' => $user->id, 'space_id' => $spaceId, 'account_id' => $account->id, 'archived_at' => now()]);
    ForecastItem::factory()->create(['user_id' => $user->id, 'space_id' => $spaceId, 'account_id' => $account->id])->delete();

    ForecastItemVersion::factory()->create(['forecast_item_id' => $item->id]);
    ForecastItemVersion::factory()->create(['forecast_item_id' => $archived->id]);
    ForecastItemOverride::factory()->create(['forecast_item_id' => $item->id]);
    ForecastMatch::factory()->create(['forecast_item_id' => $item->id]);
    ForecastExcludedTransaction::factory()->create([
        'transaction_id' => Transaction::factory()->create(['user_id' => $user->id, 'account_id' => $account->id])->id,
    ]);
    $adjustment = ForecastEstimateAdjustment::factory()->create(['user_id' => $user->id, 'space_id' => $spaceId, 'account_id' => $account->id]);
    ForecastRecurringDrop::factory()->create(['user_id' => $user->id, 'space_id' => $spaceId, 'forecast_estimate_adjustment_id' => $adjustment->id]);
    ForecastDismissal::factory()->create(['user_id' => $user->id, 'space_id' => $spaceId]);
    ForecastSnapshot::factory()->create(['user_id' => $user->id, 'space_id' => $spaceId]);
    ForecastReviewCompletion::factory()->create(['user_id' => $user->id, 'space_id' => $spaceId]);
    ForecastAccountSetting::factory()->create(['account_id' => $account->id, 'minimum_balance' => 10_000]);

    return ForecastAlert::factory()->create(['user_id' => $user->id, 'space_id' => $spaceId, 'account_id' => $account->id]);
}

/**
 * How many forecast rows `$user` has in `$spaceId`, per table.
 *
 * @return array<string, int>
 */
function forecastRowCounts(User $user, string $spaceId): array
{
    $items = ForecastItem::withTrashed()->select('id')->where('user_id', $user->id)->where('space_id', $spaceId);
    $accounts = Account::query()->select('id')->where('user_id', $user->id)->where('space_id', $spaceId);
    $transactions = Transaction::query()->select('id')->where('user_id', $user->id)->where('space_id', $spaceId);
    $alerts = ForecastAlert::query()->where('user_id', $user->id)->where('space_id', $spaceId);

    return [
        'items' => ForecastItem::withTrashed()->where('user_id', $user->id)->where('space_id', $spaceId)->count(),
        'versions' => ForecastItemVersion::query()->whereIn('forecast_item_id', $items)->count(),
        'overrides' => ForecastItemOverride::query()->whereIn('forecast_item_id', $items)->count(),
        'matches' => ForecastMatch::query()->whereIn('forecast_item_id', $items)->count(),
        'excluded' => ForecastExcludedTransaction::query()->whereIn('transaction_id', $transactions)->count(),
        'adjustments' => ForecastEstimateAdjustment::query()->where('user_id', $user->id)->where('space_id', $spaceId)->count(),
        'drops' => ForecastRecurringDrop::query()->where('user_id', $user->id)->where('space_id', $spaceId)->count(),
        'dismissals' => ForecastDismissal::query()->where('user_id', $user->id)->where('space_id', $spaceId)->count(),
        'snapshots' => ForecastSnapshot::query()->where('user_id', $user->id)->where('space_id', $spaceId)->count(),
        'completions' => ForecastReviewCompletion::query()->where('user_id', $user->id)->where('space_id', $spaceId)->count(),
        'settings' => ForecastAccountSetting::query()->whereIn('account_id', $accounts)->count(),
        'alerts' => $alerts->count(),
    ];
}

/**
 * @return array<string, int>
 */
function fullForecast(): array
{
    return ['items' => 3, 'versions' => 2, 'overrides' => 1, 'matches' => 1, 'excluded' => 1, 'adjustments' => 1, 'drops' => 1, 'dismissals' => 1, 'snapshots' => 1, 'completions' => 1, 'settings' => 1, 'alerts' => 1];
}

it('deletes every forecast row of the user in the space they are in', function () {
    seedForecastRows($this->user, $this->spaceId);
    expect(forecastRowCounts($this->user, $this->spaceId))->toBe(fullForecast());

    $this->actingAs($this->user)->post(route('forecast.start-over'))->assertRedirect(route('forecast.index'));

    expect(forecastRowCounts($this->user, $this->spaceId))->each->toBe(0)
        ->and(ForecastItem::withTrashed()->count())->toBe(0);
});

it('leaves no row behind in any forecast table', function () {
    seedForecastRows($this->user, $this->spaceId);

    $this->actingAs($this->user)->post(route('forecast.start-over'))->assertRedirect();

    // forecast_recurring_kinds and forecast_recurring_views are the
    // Transactions page's recurring charges panel's (upstream #1451, #1460),
    // not the forecast's: starting over keeps them, as upstream does (see
    // the next tests).
    $tables = collect(Schema::getTableListing(schemaQualified: false))
        ->filter(fn (string $table): bool => str_starts_with($table, 'forecast_'))
        ->reject(fn (string $table): bool => in_array($table, ['forecast_recurring_kinds', 'forecast_recurring_views'], true));

    expect($tables)->not->toBeEmpty();
    $tables->each(fn (string $table) => expect(DB::table($table)->count())->toBe(0, "{$table} kept rows"));
});

it('keeps the kinds the user gave their recurring charges on the Transactions page', function () {
    seedForecastRows($this->user, $this->spaceId);
    $kind = ForecastRecurringKind::query()->create([
        'user_id' => $this->user->id,
        'space_id' => $this->spaceId,
        'charge_key' => sha1('netflix'),
        'kind' => RecurringChargeKind::Fixed,
        'source' => RecurringChargeKindSource::User,
    ]);

    $this->actingAs($this->user)->post(route('forecast.start-over'))->assertRedirect(route('forecast.index'));

    expect(forecastRowCounts($this->user, $this->spaceId))->each->toBe(0)
        ->and(ForecastRecurringKind::query()->sole()->only(['id', 'charge_key', 'kind']))
        ->toBe(['id' => $kind->id, 'charge_key' => sha1('netflix'), 'kind' => RecurringChargeKind::Fixed]);
});

it('keeps the charges the user has seen on the Transactions page', function () {
    seedForecastRows($this->user, $this->spaceId);
    $view = ForecastRecurringView::factory()->create([
        'user_id' => $this->user->id,
        'space_id' => $this->spaceId,
        'charge_key' => sha1('netflix'),
    ]);

    $this->actingAs($this->user)->post(route('forecast.start-over'))->assertRedirect(route('forecast.index'));

    expect(forecastRowCounts($this->user, $this->spaceId))->each->toBe(0)
        ->and(ForecastRecurringView::query()->sole()->only(['id', 'charge_key']))
        ->toBe(['id' => $view->id, 'charge_key' => sha1('netflix')]);
});

/**
 * Every row of every table outside the forecast, by table, so "nothing else
 * changed" is one comparison.
 *
 * @return array<string, string>
 */
function startOverOutsideForecast(): array
{
    return collect(Schema::getTableListing(schemaQualified: false))
        ->reject(fn (string $table): bool => str_starts_with($table, 'forecast_'))
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->get()->toJson()])
        ->all();
}

it('changes nothing outside the forecast: transactions, accounts, budgets, categories, recurring series (sync adaptation)', function () {
    // Any signed-in request stores the user's flags and their last activity:
    // one first, so the comparison below sees only what starting over does.
    $this->actingAs($this->user)->get(route('dashboard'))->assertOk();
    $alert = seedForecastRows($this->user, $this->spaceId);
    $account = Account::query()->findOrFail($alert->account_id);
    $category = Category::factory()->create(['user_id' => $this->user->id, 'space_id' => $this->spaceId]);
    AccountBalance::factory()->create(['account_id' => $account->id, 'balance_date' => '2026-11-20', 'balance' => 100000]);
    $transaction = Transaction::factory()->create(['user_id' => $this->user->id, 'account_id' => $account->id, 'category_id' => $category->id]);
    Budget::factory()->create(['user_id' => $this->user->id, 'space_id' => $this->spaceId]);
    // The retired recurring model's tables stay until a later PR drops them, with
    // no model left to write them: a row each, written by hand.
    $seriesId = (string) Str::uuid();
    DB::table('recurring_series')->insert([
        'id' => $seriesId,
        'user_id' => $this->user->id,
        'space_id' => $this->spaceId,
        'match_field' => 'creditor_name',
        'merchant_key' => 'acme streaming',
        'display_name' => 'Acme Streaming',
        'cadence' => 'monthly',
        'interval_days' => 30,
        'expected_amount' => -1299,
        'amount_is_variable' => false,
        'currency_code' => 'EUR',
        'account_id' => $account->id,
        'category_id' => $category->id,
        'direction' => 'expense',
        'first_occurred_on' => '2026-08-21',
        'last_occurred_on' => '2026-11-21',
        'next_expected_on' => '2026-12-21',
        'occurrence_count' => 4,
        'status' => 'active',
        'user_state' => 'detected',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('recurring_series_transaction')->insert([
        'id' => (string) Str::uuid(),
        'recurring_series_id' => $seriesId,
        'transaction_id' => $transaction->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $before = startOverOutsideForecast();

    foreach (['transactions', 'accounts', 'account_balances', 'categories', 'budgets', 'recurring_series', 'recurring_series_transaction'] as $table) {
        expect(DB::table($table)->count())->toBeGreaterThan(0, "{$table} is empty, so the check below would be vacuous");
    }

    $this->actingAs($this->user)->post(route('forecast.start-over'))->assertRedirect(route('forecast.index'));

    expect(forecastRowCounts($this->user, $this->spaceId))->each->toBe(0)
        ->and(startOverOutsideForecast())->toBe($before);
});

it('keeps the forecast of another member of the same space', function () {
    $member = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    seedForecastRows($member, $this->spaceId);
    seedForecastRows($this->user, $this->spaceId);

    $this->actingAs($this->user)->post(route('forecast.start-over'))->assertRedirect();

    expect(forecastRowCounts($member, $this->spaceId))->toBe(fullForecast())
        ->and(forecastRowCounts($this->user, $this->spaceId))->each->toBe(0);
});

it('keeps the user\'s forecast in their other spaces', function () {
    $otherSpace = Space::factory()->create(['owner_id' => $this->user->id]);
    seedForecastRows($this->user, $otherSpace->id);
    seedForecastRows($this->user, $this->spaceId);

    $this->actingAs($this->user)->post(route('forecast.start-over'))->assertRedirect();

    expect(forecastRowCounts($this->user, $otherSpace->id))->toBe(fullForecast())
        ->and(forecastRowCounts($this->user, $this->spaceId))->each->toBe(0);
});

it('forgets the count of suggestions waiting for an answer', function () {
    Cache::put("forecast:new-yearly-suggestions:{$this->user->id}:{$this->spaceId}", 0, now()->addDay());

    $this->actingAs($this->user)->post(route('forecast.start-over'))->assertRedirect();

    expect(Cache::has("forecast:new-yearly-suggestions:{$this->user->id}:{$this->spaceId}"))->toBeFalse();
});

it('opens the review again, as for a new user', function () {
    seedForecastRows($this->user, $this->spaceId);

    $this->actingAs($this->user)->get(route('forecast.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('reviewPrompt.hasLines', true));

    $this->actingAs($this->user)->post(route('forecast.start-over'))->assertRedirect(route('forecast.index'));

    $this->actingAs($this->user)->get(route('forecast.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->component('forecast/index')->where('reviewPrompt.hasLines', false));
});

it('is a 404 without the Forecast flag, and deletes nothing', function () {
    seedForecastRows($this->user, $this->spaceId);
    Feature::for($this->user)->deactivate(Forecast::class);

    $this->actingAs($this->user)->post(route('forecast.start-over'))->assertNotFound();

    expect(forecastRowCounts($this->user, $this->spaceId))->toBe(fullForecast());
});

it('needs a signed-in user', function () {
    $this->post(route('forecast.start-over'))->assertRedirect(route('register'));
});
