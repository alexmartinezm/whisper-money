<?php

use App\Enums\AccountType;
use App\Enums\ForecastSuggestionKind;
use App\Features\Forecast;
use App\Models\Account;
use App\Models\AccountBalance;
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
use App\Models\ForecastTransferAdjustment;
use App\Models\Space;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Forecast\Data\RecurringCharge;
use App\Services\Forecast\RecurringCharges;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/*
 * Every forecast edit names rows by id, in the URL or in the body, and the
 * forecast policies allow any create() while the rows never check whose
 * account or category they point at: the form requests are the only guard
 * (sync adaptation). The user here is a member of a shared space, which is
 * their active one. Each endpoint is tried with the ids of three others: a
 * stranger's, the user's own in their personal space, and the space owner's
 * in the shared space (the web never shows a member another member's rows).
 * Each is refused and nothing is written; the same request with the user's
 * own ids goes through, so the refusals are not vacuous.
 */

/**
 * A checking and a savings account, a parent expense category, a monthly
 * rent line whose last two payments drift, a one-off charge, and a strong
 * forecast alert in April 2027 on the checking account, all of `$user` in
 * `$space`.
 *
 * @return array{account: Account, savings: Account, category: Category, line: ForecastItem, transaction: Transaction, alert: ForecastAlert}
 */
function forecastAuthzRows(User $user, Space $space): array
{
    $account = Account::factory()->create(['user_id' => $user->id, 'space_id' => $space->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    $savings = Account::factory()->create(['user_id' => $user->id, 'space_id' => $space->id, 'type' => AccountType::Savings, 'currency_code' => 'EUR']);
    AccountBalance::factory()->create(['account_id' => $account->id, 'balance_date' => '2026-11-20', 'balance' => 100000]);
    AccountBalance::factory()->create(['account_id' => $savings->id, 'balance_date' => '2026-11-20', 'balance' => 900000]);
    $category = forecastExpenseCategory($user);
    $category->forceFill(['space_id' => $space->id])->save();
    $line = ForecastItem::factory()->amount(-190000)->create([
        'user_id' => $user->id,
        'space_id' => $space->id,
        'account_id' => $account->id,
        'name' => 'Rent',
        'anchor_date' => '2026-01-05',
        'amount_tolerance' => 1000,
    ]);

    foreach (['2026-10-05' => -200000, '2026-11-05' => -201000] as $date => $paid) {
        ForecastMatch::factory()->create([
            'forecast_item_id' => $line->id,
            'occurrence_date' => $date,
            'transaction_id' => Transaction::withoutEvents(fn () => forecastCharge($account, $date, $paid, 'RENT', attributes: ['space_id' => $space->id]))->id,
            'deviation' => $paid + 190000,
        ]);
    }

    $transaction = Transaction::withoutEvents(fn () => forecastCharge($account, '2026-11-10', -90000, 'TALLER MECANICO', attributes: ['space_id' => $space->id]));

    // Without model events nothing fills the space in: name it.
    expect($transaction->space_id)->toBe($space->id);

    $alert = ForecastAlert::factory()->create(['user_id' => $user->id, 'space_id' => $space->id, 'account_id' => $account->id, 'month' => '2027-04-01']);

    return ['account' => $account, 'savings' => $savings, 'category' => $category, 'line' => $line, 'transaction' => $transaction, 'alert' => $alert];
}

/**
 * Everything an edit could write, so "nothing was written" is one comparison.
 *
 * @return array<string, mixed>
 */
function forecastAuthzWrites(): array
{
    return [
        'items' => ForecastItem::query()->orderBy('id')->get(['id', 'anchor_date', 'frequency', 'ends_on', 'archived_at'])->toArray(),
        'versions' => ForecastItemVersion::query()->count(),
        'overrides' => ForecastItemOverride::query()->count(),
        'adjustments' => ForecastEstimateAdjustment::query()->count(),
        'transfer adjustments' => ForecastTransferAdjustment::query()->orderBy('id')->get(['id', 'ends_on'])->toArray(),
        'settings' => ForecastAccountSetting::query()->count(),
        'exclusions' => ForecastExcludedTransaction::query()->count(),
        'alerts' => ForecastAlert::query()->orderBy('id')->get(['id', 'snoozed_until', 'resolved_at'])->toArray(),
        'drops' => ForecastRecurringDrop::query()->orderBy('id')->get(['id', 'reduction'])->toArray(),
        'kept' => ForecastDismissal::query()->where('kind', ForecastSuggestionKind::Kept)->orderBy('id')->pluck('id')->all(),
        'kinds' => ForecastRecurringKind::query()->orderBy('id')->get(['id', 'kind'])->toArray(),
        'views' => ForecastRecurringView::query()->orderBy('id')->get(['id', 'charge_key', 'seen_at'])->toArray(),
    ];
}

/**
 * Takes one of the user's accounts out of the forecast: archived, or left
 * out in its forecast settings.
 */
function forecastAuthzSetAside(Account $account, string $state): void
{
    if ($state === 'archived') {
        $account->forceFill(['archived_at' => now()])->save();

        return;
    }

    ForecastAccountSetting::query()->updateOrCreate(['account_id' => $account->id], ['included' => false]);
}

dataset('set-aside accounts', ['archived' => 'archived', 'left out of the forecast' => 'excluded']);

beforeEach(function () {
    $this->travelTo('2026-11-26 12:00:00');

    $owner = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $household = Space::factory()->create(['owner_id' => $owner->id]);
    $this->user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $personal = $this->user->provisionPersonalSpace();
    $household->members()->attach($this->user->id, ['id' => (string) Str::uuid(), 'role' => 'member']);
    $this->user->forceFill(['current_space_id' => $household->id])->save();
    Feature::for($this->user)->activate(Forecast::class);
    $stranger = User::factory()->create(['currency_code' => 'EUR']);

    $this->rows = [
        'mine' => forecastAuthzRows($this->user, $household),
        'stranger' => forecastAuthzRows($stranger, $stranger->provisionPersonalSpace()),
        'elsewhere' => forecastAuthzRows($this->user, $personal),
        'member' => forecastAuthzRows($owner, $household),
    ];

    expect($this->user->fresh()->activeSpace()->id)->toBe($household->id);
});

dataset('foreign rows', [
    'another user\'s' => 'stranger',
    'the user\'s own in another space' => 'elsewhere',
    'another member\'s in the same space' => 'member',
]);

/*
 * The endpoints that name a row in the URL: the row is looked up, and one
 * that is not the user's in their active space reads as missing.
 */
dataset('row endpoints', [
    'change a line (PATCH forecast/items/{item})' => [fn (array $rows) => ['patch', route('forecast.items.update', $rows['line']), ['scope' => 'from_here', 'occurrence_date' => '2027-01-05', 'amount' => 1, 'day' => 20]]],
    'stop forecasting a line (DELETE forecast/items/{item})' => [fn (array $rows) => ['delete', route('forecast.items.destroy', $rows['line']), []]],
    'accept a drift (POST forecast/items/{item}/drift)' => [fn (array $rows) => ['post', route('forecast.items.drift', $rows['line']), []]],
    'answer a spike as one-off (POST forecast/spikes/{transaction})' => [fn (array $rows) => ['post', route('forecast.spikes.store', $rows['transaction']), ['answer' => 'one_off']]],
    'answer a spike as repeating (POST forecast/spikes/{transaction})' => [fn (array $rows) => ['post', route('forecast.spikes.store', $rows['transaction']), ['answer' => 'repeats']]],
    'change an account (PATCH forecast/accounts/{account})' => [fn (array $rows) => ['patch', route('forecast.accounts.update', $rows['account']), ['minimum_balance' => 1, 'annual_rate' => 2, 'included' => false]]],
]);

it('refuses a row of someone else, or of another space, named in the URL, and writes nothing', function (Closure $endpoint, string $whose) {
    [$method, $url, $data] = $endpoint($this->rows[$whose]);
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)->{$method}($url, $data)->assertNotFound();

    expect(forecastAuthzWrites())->toBe($before);
})->with('row endpoints')->with('foreign rows');

it('lets the user act on their own row with the same request', function (Closure $endpoint) {
    [$method, $url, $data] = $endpoint($this->rows['mine']);
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)->{$method}($url, $data)->assertRedirect()->assertSessionHasNoErrors();

    expect(forecastAuthzWrites())->not->toBe($before);
})->with('row endpoints');

/*
 * The endpoints that name an account in the body: each id is validated
 * against the accounts the forecast includes, so a foreign one is a
 * validation error on its field.
 */
dataset('body accounts', [
    'the account of a new line (POST forecast/items)' => [fn (array $mine, Account $theirs) => ['forecast.items.store', ['type' => 'expense', 'name' => 'Gifts', 'account_id' => $theirs->id, 'amount' => 100, 'date' => '2026-12-15', 'frequency' => 'once'], 'account_id']],
    'the source account of a transfer (POST forecast/items)' => [fn (array $mine, Account $theirs) => ['forecast.items.store', ['type' => 'transfer', 'account_id' => $theirs->id, 'destination_account_id' => $mine['savings']->id, 'amount' => 100, 'date' => '2026-12-15', 'frequency' => 'once'], 'account_id']],
    'the other side of a transfer (POST forecast/items)' => [fn (array $mine, Account $theirs) => ['forecast.items.store', ['type' => 'transfer', 'account_id' => $mine['savings']->id, 'destination_account_id' => $theirs->id, 'amount' => 100, 'date' => '2026-12-15', 'frequency' => 'once'], 'destination_account_id']],
    'the account of an estimate (POST forecast/estimates)' => [fn (array $mine, Account $theirs) => ['forecast.estimates.store', ['account_id' => $theirs->id, 'category_id' => $mine['category']->id, 'month' => '2026-12', 'amount' => 100, 'scope' => 'from_here'], 'account_id']],
    'the account of an "Other income" estimate (POST forecast/estimates)' => [fn (array $mine, Account $theirs) => ['forecast.estimates.store', ['account_id' => $theirs->id, 'category_id' => null, 'kind' => 'income', 'month' => '2026-12', 'amount' => 100, 'scope' => 'from_here'], 'account_id']],
]);

/*
 * The endpoints that name a category in the body: it must be a live one of
 * the user's own, in any of their spaces, as the sheets' picker offers.
 */
dataset('body categories', [
    'the category of a new line (POST forecast/items)' => [fn (array $mine, Category $category) => ['forecast.items.store', ['type' => 'expense', 'name' => 'Gifts', 'account_id' => $mine['account']->id, 'category_id' => $category->id, 'amount' => 100, 'date' => '2026-12-15', 'frequency' => 'once'], 'category_id']],
    'the category of an estimate (POST forecast/estimates)' => [fn (array $mine, Category $category) => ['forecast.estimates.store', ['account_id' => $mine['account']->id, 'category_id' => $category->id, 'month' => '2026-12', 'amount' => 100, 'scope' => 'from_here'], 'category_id']],
]);

it('refuses an account of someone else, or of another space, in the body, and writes nothing', function (Closure $request, string $whose) {
    [$route, $data, $field] = $request($this->rows['mine'], $this->rows[$whose]['account']);
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)->post(route($route), $data)->assertSessionHasErrors($field);

    expect(forecastAuthzWrites())->toBe($before);
})->with('body accounts')->with('foreign rows');

it('refuses an account of the user\'s own that is archived or left out of the forecast, in the body, and writes nothing', function (Closure $request, string $state) {
    $account = Account::factory()->create(['user_id' => $this->user->id, 'space_id' => $this->user->activeSpace()->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    forecastAuthzSetAside($account, $state);
    [$route, $data, $field] = $request($this->rows['mine'], $account);
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)->post(route($route), $data)->assertSessionHasErrors($field);

    expect(forecastAuthzWrites())->toBe($before);
})->with('body accounts')->with('set-aside accounts');

it('takes the same body with the user\'s own account', function (Closure $request) {
    [$route, $data] = $request($this->rows['mine'], $this->rows['mine']['account']);
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)->post(route($route), $data)->assertSessionHasNoErrors();

    expect(forecastAuthzWrites())->not->toBe($before);
})->with('body accounts');

it('refuses a category of someone else\'s, the space owner\'s included, and writes nothing', function (Closure $request, string $whose) {
    [$route, $data, $field] = $request($this->rows['mine'], $this->rows[$whose]['category']);
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)->post(route($route), $data)->assertSessionHasErrors($field);

    expect(forecastAuthzWrites())->toBe($before);
})->with('body categories')->with([
    'another user\'s' => 'stranger',
    'another member\'s in the same space' => 'member',
]);

it('takes a category of the user\'s own, in the active space or another of theirs', function (Closure $request, string $whose) {
    [$route, $data] = $request($this->rows['mine'], $this->rows[$whose]['category']);
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)->post(route($route), $data)->assertSessionHasNoErrors();

    expect(forecastAuthzWrites())->not->toBe($before);
})->with('body categories')->with([
    'in the active space' => 'mine',
    'in another of the user\'s spaces' => 'elsewhere',
]);

it('refuses a deleted category of the user\'s own', function (Closure $request) {
    $category = $this->rows['mine']['category'];
    $category->delete();
    [$route, $data, $field] = $request($this->rows['mine'], $category);
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)->post(route($route), $data)->assertSessionHasErrors($field);

    expect(forecastAuthzWrites())->toBe($before);
})->with('body categories');

it('reads an archived line of the user\'s own as missing, and writes nothing', function (Closure $endpoint) {
    $this->rows['mine']['line']->forceFill(['archived_at' => now()])->save();
    [$method, $url, $data] = $endpoint($this->rows['mine']);
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)->{$method}($url, $data)->assertNotFound();

    expect(forecastAuthzWrites())->toBe($before);
})->with([
    'change it' => [fn (array $rows) => ['patch', route('forecast.items.update', $rows['line']), ['scope' => 'from_here', 'occurrence_date' => '2027-01-05', 'amount' => 1, 'day' => 20]]],
    'stop forecasting it' => [fn (array $rows) => ['delete', route('forecast.items.destroy', $rows['line']), []]],
    'accept its drift' => [fn (array $rows) => ['post', route('forecast.items.drift', $rows['line']), []]],
]);

it('reads a spike on an account of the user\'s own that is archived or left out of the forecast as missing, and writes nothing', function (string $state, string $answer) {
    $account = $this->rows['mine']['account'];
    forecastAuthzSetAside($account, $state);
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)
        ->post(route('forecast.spikes.store', $this->rows['mine']['transaction']), ['answer' => $answer])
        ->assertNotFound();

    expect(forecastAuthzWrites())->toBe($before);
})->with('set-aside accounts')->with(['one_off', 'repeats']);

/*
 * Snoozing a forecast alert from the dashboard names it in the URL: one that
 * is not the user's in their active space reads as missing, and nothing is
 * put away (sync adaptation; upstream answered 403 for someone else's).
 */
it('refuses to snooze an alert of someone else, or of another space, and writes nothing', function (string $whose) {
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)->post(route('forecast.alerts.snooze', $this->rows[$whose]['alert']))->assertNotFound();

    expect(forecastAuthzWrites())->toBe($before);
})->with('foreign rows');

it('snoozes the user\'s own alert with the same request', function () {
    $alert = $this->rows['mine']['alert'];

    $this->actingAs($this->user)->post(route('forecast.alerts.snooze', $alert))->assertNoContent();

    expect($alert->fresh()->snoozed_until->toDateString())->toBe('2027-03-01');
});

/*
 * A usual transfer between the user's accounts is named by its two accounts
 * in the body (sync adaptation, see TransferAdjustments). The pair is looked
 * up among the transfers the forecast learns for the user in their active
 * space, so the accounts of someone else, or of another space, read as a
 * transfer that does not exist. An account it is moved to is validated
 * like any other account in a body.
 */

/**
 * Books three months of a transfer of 300 from the source's checking
 * account to its savings account, which its forecast then learns.
 *
 * @param  array{account: Account, savings: Account}  $rows
 */
function forecastAuthzUsualTransfer(array $rows): void
{
    foreach (['2026-08-20', '2026-09-20', '2026-10-20'] as $date) {
        Transaction::withoutEvents(function () use ($rows, $date): void {
            forecastCharge($rows['account'], $date, -30000, 'TO SAVINGS', attributes: ['space_id' => $rows['account']->space_id]);
            forecastCharge($rows['savings'], $date, 30000, 'FROM CHECKING', attributes: ['space_id' => $rows['savings']->space_id]);
        });
    }
}

/**
 * The body that names a source's usual transfer.
 *
 * @param  array{account: Account, savings: Account}  $rows
 * @return array<string, mixed>
 */
function forecastAuthzTransferBody(array $rows): array
{
    return ['from_account_id' => $rows['account']->id, 'to_account_id' => $rows['savings']->id, 'month' => '2026-12', 'scope' => 'from_here', 'amount' => 0];
}

it('reads a usual transfer of someone else, or of another space, as missing, and writes nothing', function (string $whose) {
    forecastAuthzUsualTransfer($this->rows['mine']);
    forecastAuthzUsualTransfer($this->rows[$whose]);
    // Theirs is stopped already: undoing it must not reach their row.
    ForecastTransferAdjustment::factory()->create([
        'user_id' => $this->rows[$whose]['account']->user_id,
        'space_id' => $this->rows[$whose]['account']->space_id,
        'from_account_id' => $this->rows[$whose]['account']->id,
        'to_account_id' => $this->rows[$whose]['savings']->id,
    ]);
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)->post(route('forecast.transfers.store'), forecastAuthzTransferBody($this->rows[$whose]))->assertNotFound();
    $this->actingAs($this->user)->delete(route('forecast.transfers.destroy'), forecastAuthzTransferBody($this->rows[$whose]))->assertNotFound();
    // One end the user's own, the other theirs: still no transfer of the user's.
    $this->actingAs($this->user)->post(route('forecast.transfers.store'), [...forecastAuthzTransferBody($this->rows['mine']), 'to_account_id' => $this->rows[$whose]['savings']->id])->assertNotFound();

    expect(forecastAuthzWrites())->toBe($before);
})->with('foreign rows');

it('refuses to move a usual transfer to an account of someone else, or of another space, and writes nothing', function (string $field, string $whose) {
    forecastAuthzUsualTransfer($this->rows['mine']);
    $mine = $this->rows['mine'];
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)->post(route('forecast.transfers.store'), [
        ...forecastAuthzTransferBody($mine),
        'amount' => null,
        'new_from_account_id' => $mine['account']->id,
        'new_to_account_id' => $mine['savings']->id,
        $field => $this->rows[$whose]['account']->id,
    ])->assertSessionHasErrors($field);

    expect(forecastAuthzWrites())->toBe($before);
})->with(['new_from_account_id', 'new_to_account_id'])->with('foreign rows');

it('refuses to move a usual transfer to an account of the user\'s own that is archived or left out of the forecast', function (string $state) {
    forecastAuthzUsualTransfer($this->rows['mine']);
    $mine = $this->rows['mine'];
    $account = Account::factory()->create(['user_id' => $this->user->id, 'space_id' => $this->user->activeSpace()->id, 'type' => AccountType::Savings, 'currency_code' => 'EUR']);
    forecastAuthzSetAside($account, $state);
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)->post(route('forecast.transfers.store'), [...forecastAuthzTransferBody($mine), 'amount' => null, 'new_from_account_id' => $mine['account']->id, 'new_to_account_id' => $account->id])
        ->assertSessionHasErrors('new_to_account_id');

    expect(forecastAuthzWrites())->toBe($before);
})->with('set-aside accounts');

it('adjusts the user\'s own usual transfer with the same requests, under the user and their active space', function () {
    forecastAuthzUsualTransfer($this->rows['mine']);
    $mine = $this->rows['mine'];
    $other = Account::factory()->create(['user_id' => $this->user->id, 'space_id' => $this->user->activeSpace()->id, 'type' => AccountType::Savings, 'currency_code' => 'EUR']);

    $this->actingAs($this->user)->post(route('forecast.transfers.store'), [...forecastAuthzTransferBody($mine), 'new_from_account_id' => $mine['account']->id, 'new_to_account_id' => $other->id])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(ForecastTransferAdjustment::query()->orderBy('amount')->get()->map(fn (ForecastTransferAdjustment $adjustment): array => $adjustment->only(['user_id', 'space_id', 'from_account_id', 'to_account_id', 'amount', 'new_to_account_id']))->all())->toBe([
        ['user_id' => $this->user->id, 'space_id' => $this->user->activeSpace()->id, 'from_account_id' => $mine['account']->id, 'to_account_id' => $mine['savings']->id, 'amount' => null, 'new_to_account_id' => $other->id],
        ['user_id' => $this->user->id, 'space_id' => $this->user->activeSpace()->id, 'from_account_id' => $mine['account']->id, 'to_account_id' => $mine['savings']->id, 'amount' => 0, 'new_to_account_id' => null],
    ]);

    $this->actingAs($this->user)->delete(route('forecast.transfers.destroy'), forecastAuthzTransferBody($mine))->assertRedirect()->assertSessionHasNoErrors();

    expect(ForecastTransferAdjustment::query()->count())->toBe(0);
});

/*
 * Starting over names no row: it deletes the forecast of the signed-in user
 * in their active space. Each of the three others keeps every forecast row
 * it has, in every forecast table, while the user's own go (sync
 * adaptation).
 */

/**
 * Gives one source a row in each forecast table its rows above leave empty:
 * a version and an override of its line, a one-off exclusion of its charge,
 * an estimate, a charge dropped from it, a usual transfer stopped, a
 * dismissed suggestion, a frozen month and account settings.
 *
 * @param  array{account: Account, savings: Account, line: ForecastItem, transaction: Transaction}  $rows
 */
function forecastAuthzFillEveryTable(array $rows): void
{
    $account = $rows['account'];
    $owned = ['user_id' => $account->user_id, 'space_id' => $account->space_id];

    ForecastItemVersion::factory()->create(['forecast_item_id' => $rows['line']->id]);
    ForecastItemOverride::factory()->create(['forecast_item_id' => $rows['line']->id]);
    ForecastExcludedTransaction::factory()->create(['transaction_id' => $rows['transaction']->id]);
    $adjustment = ForecastEstimateAdjustment::factory()->create([...$owned, 'account_id' => $account->id]);
    ForecastRecurringDrop::factory()->create([...$owned, 'forecast_estimate_adjustment_id' => $adjustment->id]);
    ForecastTransferAdjustment::factory()->create([...$owned, 'from_account_id' => $account->id, 'to_account_id' => $rows['savings']->id]);
    ForecastDismissal::factory()->create($owned);
    ForecastSnapshot::factory()->create($owned);
    ForecastReviewCompletion::factory()->create($owned);
    ForecastAccountSetting::factory()->create(['account_id' => $account->id, 'minimum_balance' => 10_000]);
}

/**
 * The forecast rows of one source, its user in its space, table by table.
 *
 * @param  array{account: Account}  $rows
 * @return array<string, int>
 */
function forecastAuthzForecastOf(array $rows): array
{
    $userId = $rows['account']->user_id;
    $spaceId = $rows['account']->space_id;
    $items = ForecastItem::withTrashed()->select('id')->where('user_id', $userId)->where('space_id', $spaceId);
    $owned = fn (string $model): int => $model::query()->where('user_id', $userId)->where('space_id', $spaceId)->count();

    return [
        'items' => ForecastItem::withTrashed()->where('user_id', $userId)->where('space_id', $spaceId)->count(),
        'versions' => ForecastItemVersion::query()->whereIn('forecast_item_id', $items)->count(),
        'overrides' => ForecastItemOverride::query()->whereIn('forecast_item_id', $items)->count(),
        'matches' => ForecastMatch::query()->whereIn('forecast_item_id', $items)->count(),
        'exclusions' => ForecastExcludedTransaction::query()
            ->whereIn('transaction_id', Transaction::query()->select('id')->where('user_id', $userId)->where('space_id', $spaceId))->count(),
        'adjustments' => $owned(ForecastEstimateAdjustment::class),
        'drops' => $owned(ForecastRecurringDrop::class),
        'transfer adjustments' => $owned(ForecastTransferAdjustment::class),
        'dismissals' => $owned(ForecastDismissal::class),
        'snapshots' => $owned(ForecastSnapshot::class),
        'completions' => $owned(ForecastReviewCompletion::class),
        'settings' => ForecastAccountSetting::query()
            ->whereIn('account_id', Account::query()->select('id')->where('user_id', $userId)->where('space_id', $spaceId))->count(),
        'alerts' => $owned(ForecastAlert::class),
    ];
}

it('starts over only the user\'s own forecast in the active space, and keeps someone else\'s or another space\'s', function (string $whose) {
    forecastAuthzFillEveryTable($this->rows['mine']);
    forecastAuthzFillEveryTable($this->rows[$whose]);
    $theirs = forecastAuthzForecastOf($this->rows[$whose]);

    expect($theirs)->each->toBeGreaterThan(0)
        ->and(forecastAuthzForecastOf($this->rows['mine']))->each->toBeGreaterThan(0);

    $this->actingAs($this->user)->post(route('forecast.start-over'))->assertRedirect(route('forecast.index'));

    expect(forecastAuthzForecastOf($this->rows[$whose]))->toBe($theirs)
        ->and(forecastAuthzForecastOf($this->rows['mine']))->each->toBe(0);
})->with('foreign rows');

/*
 * The Transactions page's "Recurring charges" panel names a charge by its
 * key in the body (sync adaptation). A key is looked up among the charges
 * the user pays in their active space, on the accounts the forecast
 * includes, as RecurringCharges last worked them out: it keeps them three
 * days per user and space (upstream #1551). One of someone else's or of
 * another space is never among them. One of an account set aside reads as
 * missing when the charges are worked out after it was set aside: while
 * none are kept, or once they are forgotten. Keeping and dropping a charge,
 * and undoing either, went with upstream #1458.
 */

/**
 * Books a gym the source pays every month on its checking account, and
 * returns that charge's key, as the source's own panel names it. Worked out
 * for the owner's today, so it keeps nothing for the requests that follow
 * (see RecurringCharges): those read the charges as they are then.
 *
 * @param  array{account: Account, category: Category}  $rows
 */
function forecastAuthzCharge(array $rows): string
{
    $account = $rows['account'];

    foreach (['2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11'] as $month) {
        Transaction::withoutEvents(fn () => forecastCharge($account, "{$month}-02", -4500, 'GYM', $rows['category'], ['space_id' => $account->space_id, 'creditor_name' => 'Basic Fit']));
    }

    $owner = User::query()->findOrFail($account->user_id);
    $charges = app(RecurringCharges::class)->for($owner, $account->space_id, $owner->localToday()->toDateString());

    return collect($charges)->firstOrFail(fn (RecurringCharge $charge): bool => $charge->name === 'Basic Fit')->key;
}

it('reads a charge on an account of the user\'s own that is archived or left out of the forecast as missing while no charges are kept', function (string $state) {
    $key = forecastAuthzCharge($this->rows['mine']);
    forecastAuthzSetAside($this->rows['mine']['account'], $state);
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)->put(route('forecast.recurring-charges.kinds.update'), ['key' => $key, 'kind' => 'fixed'])->assertNotFound();

    $opened = $this->actingAs($this->user)->getJson(route('forecast.recurring-charges.show', $key))->assertNotFound();

    $marked = $this->actingAs($this->user)->from(route('transactions.index'))
        ->post(route('forecast.recurring-charges.views.store'), ['keys' => [$key]]);

    expect($opened->json())->not->toHaveKeys(['months', 'transactions'])
        ->and($opened->getContent())->not->toContain('GYM')
        ->and([$marked->status(), $marked->headers->get('Location')])->toBe([302, route('transactions.index')])
        ->and(forecastAuthzWrites())->toBe($before)
        ->and(ForecastRecurringKind::query()->count())->toBe(0)
        ->and(ForecastRecurringView::query()->count())->toBe(0);
})->with('set-aside accounts');

/**
 * @return array{opened: array{0: int, 1: mixed}, moved: int, marked: array{0: int, 1: ?string}}
 */
function forecastAuthzPanelAnswers(User $user, string $key): array
{
    $opened = test()->actingAs($user)->getJson(route('forecast.recurring-charges.show', $key));
    $moved = test()->actingAs($user)->put(route('forecast.recurring-charges.kinds.update'), ['key' => $key, 'kind' => 'fixed']);

    return ['opened' => [$opened->status(), $opened->json()], 'moved' => $moved->status(), 'marked' => forecastAuthzMarkSeen($user, [$key])];
}

it('answers a charge of an account archived after the panel loaded as a key nobody pays, at once: archiving forgets the kept charges', function () {
    $key = forecastAuthzCharge($this->rows['mine']);
    $kept = app(RecurringCharges::class)->for($this->user, $this->user->activeSpace()->id);

    expect(collect($kept)->pluck('key')->all())->toContain($key);

    $this->actingAs($this->user)->patch(route('accounts.archived', $this->rows['mine']['account']), ['archived' => true])->assertRedirect()->assertSessionHasNoErrors();
    $before = forecastAuthzWrites();

    expect($this->rows['mine']['account']->fresh()->archived_at)->not->toBeNull()
        ->and(forecastAuthzPanelAnswers($this->user, $key))->toBe(forecastAuthzPanelAnswers($this->user, sha1('nobody pays this')))
        ->and(forecastAuthzPanelAnswers($this->user, $key)['opened'][0])->toBe(404)
        ->and(forecastAuthzWrites())->toBe($before)
        ->and(ForecastRecurringKind::query()->count())->toBe(0)
        ->and(ForecastRecurringView::query()->count())->toBe(0);
});

it('opens, moves and marks seen the charge again, all as the user\'s own rows, once its account is unarchived', function () {
    $key = forecastAuthzCharge($this->rows['mine']);
    $spaceId = $this->user->activeSpace()->id;
    $account = $this->rows['mine']['account'];
    app(RecurringCharges::class)->for($this->user, $spaceId);
    $this->actingAs($this->user)->patch(route('accounts.archived', $account), ['archived' => true])->assertRedirect();

    expect(collect(app(RecurringCharges::class)->for($this->user, $spaceId))->pluck('key')->all())->not->toContain($key);

    $this->actingAs($this->user)->patch(route('accounts.archived', $account), ['archived' => false])->assertRedirect()->assertSessionHasNoErrors();

    expect($account->fresh()->archived_at)->toBeNull();

    $this->actingAs($this->user)->getJson(route('forecast.recurring-charges.show', $key))
        ->assertOk()
        ->assertJsonCount(12, 'months')
        ->assertJsonCount(7, 'transactions');

    $this->actingAs($this->user)->put(route('forecast.recurring-charges.kinds.update'), ['key' => $key, 'kind' => 'fixed'])->assertRedirect()->assertSessionHasNoErrors();

    expect(forecastAuthzMarkSeen($this->user, [$key]))->toBe([302, route('transactions.index')])
        ->and(ForecastRecurringKind::query()->sole()->only(['user_id', 'space_id', 'charge_key']))->toBe(['user_id' => $this->user->id, 'space_id' => $spaceId, 'charge_key' => $key])
        ->and(ForecastRecurringView::query()->sole()->only(['user_id', 'space_id', 'charge_key']))->toBe(['user_id' => $this->user->id, 'space_id' => $spaceId, 'charge_key' => $key]);
});

it('reads a charge as missing at once when its account is left out of the forecast after the panel loaded: leaving it out forgets the kept charges', function () {
    Feature::for($this->user)->activate(Forecast::class);
    $key = forecastAuthzCharge($this->rows['mine']);
    app(RecurringCharges::class)->for($this->user, $this->user->activeSpace()->id);

    $this->actingAs($this->user)->patch(route('forecast.accounts.update', $this->rows['mine']['account']), ['included' => false])->assertRedirect()->assertSessionHasNoErrors();

    $before = forecastAuthzWrites();

    $opened = $this->actingAs($this->user)->getJson(route('forecast.recurring-charges.show', $key))->assertNotFound();
    $this->actingAs($this->user)->put(route('forecast.recurring-charges.kinds.update'), ['key' => $key, 'kind' => 'fixed'])->assertNotFound();

    expect(forecastAuthzMarkSeen($this->user, [$key]))->toBe([302, route('transactions.index')])
        ->and($opened->json())->not->toHaveKeys(['months', 'transactions'])
        ->and(forecastAuthzWrites())->toBe($before)
        ->and(ForecastRecurringKind::query()->count())->toBe(0)
        ->and(ForecastRecurringView::query()->count())->toBe(0);
});

/*
 * The Transactions page's panel moves a charge between Subscriptions and
 * Fixed by its key in the body (upstream #1451). The key is looked up among
 * the charges the user pays in their active space (RecurringChargeRequest),
 * so one of someone else's, of another space, or one nobody pays reads as
 * missing, and nothing is stored under it (sync adaptation).
 */
it('refuses to move a charge of someone else, or of another space, between kinds, and writes nothing', function (string $whose) {
    $key = forecastAuthzCharge($this->rows[$whose]);
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)->put(route('forecast.recurring-charges.kinds.update'), ['key' => $key, 'kind' => 'fixed'])->assertNotFound();

    expect(forecastAuthzWrites())->toBe($before)
        ->and(ForecastRecurringKind::query()->count())->toBe(0);
})->with('foreign rows');

it('refuses to move a charge under a key nobody pays, and writes nothing', function () {
    forecastAuthzCharge($this->rows['mine']);
    $before = forecastAuthzWrites();

    $this->actingAs($this->user)->put(route('forecast.recurring-charges.kinds.update'), ['key' => sha1('nobody pays this'), 'kind' => 'fixed'])->assertNotFound();

    expect(forecastAuthzWrites())->toBe($before)
        ->and(ForecastRecurringKind::query()->count())->toBe(0);
});

it('moves a charge of the user\'s own between kinds with the same request', function () {
    $key = forecastAuthzCharge($this->rows['mine']);

    $this->actingAs($this->user)->put(route('forecast.recurring-charges.kinds.update'), ['key' => $key, 'kind' => 'fixed'])->assertRedirect()->assertSessionHasNoErrors();

    expect(ForecastRecurringKind::query()->sole())
        ->user_id->toBe($this->user->id)
        ->space_id->toBe($this->user->activeSpace()->id)
        ->charge_key->toBe($key);
});

/*
 * Opening the panel marks the charges it showed as seen, by their keys in
 * the body (upstream #1460). Upstream stores any key under the user and
 * their space without looking it up; here a key is looked up among the
 * charges the user pays in their active space (sync adaptation), so one of
 * someone else's, of another space or one nobody pays is dropped: the
 * response is the same as for one of the user's own, and nothing is stored.
 */

/**
 * Marks `$keys` seen from the Transactions page, as the panel does, and
 * returns the response's status and where it sends the user back to.
 *
 * @param  list<string>  $keys
 * @return array{int, string|null}
 */
function forecastAuthzMarkSeen(User $user, array $keys): array
{
    $response = test()->actingAs($user)->from(route('transactions.index'))
        ->post(route('forecast.recurring-charges.views.store'), ['keys' => $keys]);

    return [$response->status(), $response->headers->get('Location')];
}

it('answers a key of someone else\'s charge, or of another space\'s, as one of the user\'s own, and stores nothing', function (string $whose) {
    forecastAuthzCharge($this->rows['mine']);
    $key = forecastAuthzCharge($this->rows[$whose]);
    $before = forecastAuthzWrites();

    expect(forecastAuthzMarkSeen($this->user, [$key]))->toBe([302, route('transactions.index')])
        ->and(forecastAuthzWrites())->toBe($before)
        ->and(ForecastRecurringView::query()->count())->toBe(0);
})->with('foreign rows');

it('answers a key nobody pays as one of the user\'s own, and stores nothing', function () {
    forecastAuthzCharge($this->rows['mine']);
    $before = forecastAuthzWrites();

    expect(forecastAuthzMarkSeen($this->user, [sha1('nobody pays this')]))->toBe([302, route('transactions.index')])
        ->and(forecastAuthzWrites())->toBe($before)
        ->and(ForecastRecurringView::query()->count())->toBe(0);
});

it('marks a charge of the user\'s own as seen with the same request, under the user and their active space', function () {
    $key = forecastAuthzCharge($this->rows['mine']);

    expect(forecastAuthzMarkSeen($this->user, [$key]))->toBe([302, route('transactions.index')])
        ->and(ForecastRecurringView::query()->sole())
        ->user_id->toBe($this->user->id)
        ->space_id->toBe($this->user->activeSpace()->id)
        ->charge_key->toBe($key);
});

it('stores only the user\'s own keys out of a mix, once each, keeping the day each was first seen', function () {
    $mine = forecastAuthzCharge($this->rows['mine']);
    $foreign = [forecastAuthzCharge($this->rows['stranger']), forecastAuthzCharge($this->rows['elsewhere']), forecastAuthzCharge($this->rows['member']), sha1('nobody pays this')];

    expect(forecastAuthzMarkSeen($this->user, [$foreign[0], $mine, ...array_slice($foreign, 1)]))->toBe([302, route('transactions.index')]);
    $firstSeenAt = ForecastRecurringView::query()->sole()->seen_at;

    $this->travel(1)->day();

    expect(forecastAuthzMarkSeen($this->user, [$mine, ...$foreign]))->toBe([302, route('transactions.index')])
        ->and(ForecastRecurringView::query()->pluck('charge_key')->all())->toBe([$mine])
        ->and(ForecastRecurringView::query()->sole()->seen_at->equalTo($firstSeenAt))->toBeTrue();
});

/*
 * Opening a charge (upstream #1459) names it by its key in the URL, which
 * ShowRecurringChargeRequest looks up among the charges the user pays in
 * their active space, as moving it between kinds does: one of someone
 * else's, of another space or one nobody pays reads as missing and sends no
 * figure or transaction. A key that is not 40 lowercase hex characters
 * matches no route at all. The key is not a row's id, so ScopesForecastEdits
 * has nothing to look up here.
 */
it('refuses to open a charge of someone else, or of another space, and sends nothing of it', function (string $whose) {
    forecastAuthzCharge($this->rows['mine']);
    $key = forecastAuthzCharge($this->rows[$whose]);

    $response = $this->actingAs($this->user)->getJson(route('forecast.recurring-charges.show', $key))->assertNotFound();

    expect($response->json())->not->toHaveKeys(['months', 'transactions'])
        ->and($response->getContent())->not->toContain('GYM');
})->with('foreign rows');

it('refuses to open a charge under a key nobody pays', function () {
    forecastAuthzCharge($this->rows['mine']);

    $response = $this->actingAs($this->user)->getJson(route('forecast.recurring-charges.show', sha1('nobody pays this')))->assertNotFound();

    expect($response->json())->not->toHaveKeys(['months', 'transactions']);
});

it('matches no route for a key that is not 40 lowercase hex characters', function (string $key) {
    forecastAuthzCharge($this->rows['mine']);

    expect(fn () => app('router')->getRoutes()->match(Request::create("/forecast/recurring-charges/{$key}")))
        ->toThrow(NotFoundHttpException::class);

    $this->actingAs($this->user)->getJson("/forecast/recurring-charges/{$key}")->assertNotFound();
})->with([
    'upper case' => [strtoupper(sha1('gym'))],
    'one short' => [substr(sha1('gym'), 0, 39)],
    'one long' => [sha1('gym').'a'],
    'not hex' => [str_repeat('z', 40)],
]);

it('opens a charge of the user\'s own with the same request', function () {
    $key = forecastAuthzCharge($this->rows['mine']);

    $this->actingAs($this->user)->getJson(route('forecast.recurring-charges.show', $key))
        ->assertOk()
        ->assertJsonCount(12, 'months')
        ->assertJsonCount(7, 'transactions');
});
