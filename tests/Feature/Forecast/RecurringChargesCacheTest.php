<?php

use App\Actions\OpenBanking\DisconnectBankingConnection;
use App\Actions\SetAccountArchived;
use App\Enums\AccountType;
use App\Enums\ForecastFrequency;
use App\Enums\TransactionSource;
use App\Features\Forecast;
use App\Jobs\ReassignTransactionsToBudgets;
use App\Mcp\Servers\WhisperMoneyServer;
use App\Mcp\Tools\MergeTransactionSplits;
use App\Mcp\Tools\SplitTransaction;
use App\Models\Account;
use App\Models\BankingConnection;
use App\Models\Category;
use App\Models\ForecastRecurringKind;
use App\Models\ForecastRecurringView;
use App\Models\Space;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Forecast\Data\RecurringCharge;
use App\Services\Forecast\ForecastStartOver;
use App\Services\Forecast\RecurringCharges;
use App\Services\TransactionSplitter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Laravel\Pennant\Feature;
use Mockery\MockInterface;

/**
 * RecurringCharges keeps what it worked out for three days per user and
 * space, over the history recurringChargesHistory() books on 26 Nov 2026:
 * Mapfre (quarterly), Basic Fit and Netflix (monthly). A Spotify charge
 * booked after the first run is what tells a kept answer from a fresh one.
 */
beforeEach(function () {
    $this->travelTo('2026-11-26 12:00:00');

    $this->user = User::factory()->onboarded()->subscribed()->create(['currency_code' => 'EUR', 'paywall_seen_at' => now()]);
    Feature::for($this->user)->activate(Forecast::class);
    [$this->checking, $this->leisure] = recurringChargesHistory($this->user);
    $this->spaceId = $this->user->activeSpace()->id;
});

/**
 * @return list<string>
 */
function recurringChargeNames(User $user, ?string $spaceId = null, ?string $today = null): array
{
    return array_map(fn (RecurringCharge $charge): string => $charge->name, app(RecurringCharges::class)->for($user, $spaceId ?? $user->activeSpace()->id, $today));
}

function bookSpotify(Account $checking, Category $category): void
{
    foreach (['2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11'] as $month) {
        forecastCharge($checking, "{$month}-15", -1099, 'SPOTIFY', $category, ['creditor_name' => 'Spotify']);
    }
}

it('works the charges out once and reads them back without touching the history for three days', function () {
    expect(recurringChargeNames($this->user))->toBe(['Mapfre', 'Basic Fit', 'Netflix']);

    bookSpotify($this->checking, $this->leisure);
    DB::enableQueryLog();

    expect(recurringChargeNames($this->user))->toBe(['Mapfre', 'Basic Fit', 'Netflix']);

    $this->travelTo('2026-11-29 11:59:00');
    expect(recurringChargeNames($this->user))->toBe(['Mapfre', 'Basic Fit', 'Netflix'])
        ->and(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, 'transactions'))->all())->toBe([]);
});

it('works them out again once three days have gone', function () {
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);

    $this->travelTo('2026-11-29 12:01:00');

    expect(recurringChargeNames($this->user))->toContain('Spotify');
});

it('always works them out afresh for a caller that names its own today', function () {
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);

    expect(recurringChargeNames($this->user, today: '2026-11-26'))->toContain('Spotify')
        ->and(recurringChargeNames($this->user))->not->toContain('Spotify');
});

it('keeps each space apart', function () {
    expect(recurringChargeNames($this->user))->toHaveCount(3)
        ->and(recurringChargeNames($this->user, (string) Str::uuid()))->toBe([]);
});

it('reads back the same charges from a store that serializes them', function () {
    config(['cache.default' => 'file']);
    Cache::store('file')->flush();

    $fresh = app(RecurringCharges::class)->for($this->user, $this->spaceId);
    $kept = app(RecurringCharges::class)->for($this->user, $this->spaceId);

    expect(Cache::store('file')->get("forecast:recurring-charges:v1:{$this->user->id}:{$this->spaceId}"))->toBeArray()->toHaveCount(3)
        ->and($kept)->toEqual($fresh)
        ->and($kept[2]->frequency)->toBe(ForecastFrequency::Monthly);

    Cache::store('file')->flush();
});

it('forgets them when the forecast covers an account or stops covering it', function (bool $included) {
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);

    $this->actingAs($this->user)->patch(route('forecast.accounts.update', $this->checking), ['included' => $included])->assertRedirect();

    expect(in_array('Spotify', recurringChargeNames($this->user), true))->toBe($included);
})->with(['covered' => true, 'left out' => false]);

it('keeps them when only the minimum balance changes', function () {
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);

    $this->actingAs($this->user)->patch(route('forecast.accounts.update', $this->checking), ['minimum_balance' => 10000])->assertRedirect();

    expect(recurringChargeNames($this->user))->not->toContain('Spotify');
});

it('forgets them on start over', function () {
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);

    app(ForecastStartOver::class)->startOver($this->user, $this->spaceId);

    expect(recurringChargeNames($this->user))->toContain('Spotify');
});

it('shows a kind the user gives a kept charge at once', function () {
    $netflix = app(RecurringCharges::class)->for($this->user, $this->spaceId)[2];

    $this->actingAs($this->user)->put(route('forecast.recurring-charges.kinds.update'), ['key' => $netflix->key, 'kind' => 'subscription'])->assertRedirect();

    $this->actingAs($this->user)->get(route('transactions.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->loadDeferredProps('recurring-charges', fn (AssertableInertia $reload) => $reload
                ->where('recurringCharges.charges.2.name', 'Netflix')
                ->where('recurringCharges.charges.2.kind', 'subscription')
                ->where('recurringCharges.charges.2.kindSource', 'user')));
});

it('keeps finding no charge too, so a history without one is not worked out on every visit', function () {
    $newcomer = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'paywall_seen_at' => now()]);

    expect(recurringChargeNames($newcomer))->toBe([]);

    recurringChargesHistory($newcomer);

    expect(recurringChargeNames($newcomer))->toBe([]);

    $this->travelTo('2026-11-29 12:01:00');

    expect(recurringChargeNames($newcomer))->toBe(['Mapfre', 'Basic Fit', 'Netflix']);
});

it('forgets them when a file import posts a row, and keeps them for a row the user adds by hand', function (string $source, bool $forgets) {
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);

    $this->actingAs($this->user)->postJson(route('transactions.store'), [
        'account_id' => $this->checking->id,
        'description' => 'Coffee',
        'transaction_date' => '2026-11-25',
        'amount' => -350,
        'currency_code' => 'EUR',
        'source' => $source,
    ])->assertCreated();

    expect(in_array('Spotify', recurringChargeNames($this->user), true))->toBe($forgets);
})->with([
    'imported' => [TransactionSource::Imported->value, true],
    'added by hand' => [TransactionSource::ManuallyCreated->value, false],
]);

it('leaves out of the panel the kept charges of an account deleted since', function () {
    $savings = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Joint', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    bookSpotify($savings, $this->leisure);
    expect(recurringChargeNames($this->user))->toContain('Spotify');

    $savings->delete();

    $this->actingAs($this->user)->get(route('transactions.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->loadDeferredProps('recurring-charges', fn (AssertableInertia $reload) => $reload
                ->has('recurringCharges.charges', 3)
                ->where('recurringCharges.totals', [['currencyCode' => 'EUR', 'monthly' => 16099, 'yearly' => 193188]])));
});

/**
 * @return list<RecurringCharge>
 */
function freshRecurringCharges(User $user, string $spaceId): array
{
    return app(RecurringCharges::class)->for($user, $spaceId, $user->localToday()->toDateString());
}

/**
 * @return list<string>
 */
function recurringChargeTransactionIds(User $user, string $spaceId): array
{
    return collect(app(RecurringCharges::class)->for($user, $spaceId))->pluck('transactionIds')->flatten()->all();
}

function novemberGym(Account $checking): Transaction
{
    return Transaction::query()->where('account_id', $checking->id)->where('transaction_date', '2026-11-02')->sole();
}

it('forgets them when an account is archived, leaving its charges out of the panel, and again when it is unarchived', function () {
    $joint = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Joint', 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
    bookSpotify($joint, $this->leisure);
    expect(recurringChargeNames($this->user))->toContain('Spotify');

    app(SetAccountArchived::class)->handle($joint, true);

    expect(app(RecurringCharges::class)->for($this->user, $this->spaceId))->toEqual(freshRecurringCharges($this->user, $this->spaceId))
        ->and(recurringChargeNames($this->user))->toBe(['Mapfre', 'Basic Fit', 'Netflix']);

    $this->actingAs($this->user)->get(route('transactions.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->loadDeferredProps('recurring-charges', fn (AssertableInertia $reload) => $reload
                ->has('recurringCharges.charges', 3)
                ->where('recurringCharges.charges', fn (Collection $charges): bool => ! $charges->pluck('accountId')->contains($joint->id))));

    app(SetAccountArchived::class)->handle($joint->fresh(), false);

    expect(app(RecurringCharges::class)->for($this->user, $this->spaceId))->toEqual(freshRecurringCharges($this->user, $this->spaceId))
        ->and(recurringChargeNames($this->user))->toContain('Spotify');
});

it('keeps them when archiving an account fails validation or rolls back', function (Closure $archive) {
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);

    $archive($this, $this->checking);

    expect($this->checking->fresh()->archived_at)->toBeNull()
        ->and(recurringChargeNames($this->user))->toBe(['Mapfre', 'Basic Fit', 'Netflix']);
})->with([
    'refused by validation' => [function ($test, Account $account): void {
        $test->actingAs($test->user)->patch(route('accounts.archived', $account), ['archived' => 'soon'])->assertSessionHasErrors('archived');
    }],
    'rolled back' => [function ($test, Account $account): void {
        Account::updating(fn (): never => throw new RuntimeException('The write failed.'));

        expect(fn () => app(SetAccountArchived::class)->handle($account, true))->toThrow(RuntimeException::class, 'The write failed.');
    }],
]);

it('forgets them when a payment of a kept charge is split, and again when it is merged back', function () {
    $gym = novemberGym($this->checking);
    expect(recurringChargeTransactionIds($this->user, $this->spaceId))->toContain($gym->id);

    $parts = app(TransactionSplitter::class)->split($gym, [['amount' => -3000, 'category_id' => $gym->category_id], ['amount' => -1500]]);

    expect(app(RecurringCharges::class)->for($this->user, $this->spaceId))->toEqual(freshRecurringCharges($this->user, $this->spaceId))
        ->and(recurringChargeTransactionIds($this->user, $this->spaceId))->toContain(...$parts->pluck('id')->all())
        ->and(recurringChargeTransactionIds($this->user, $this->spaceId))->not->toContain($gym->id);

    app(TransactionSplitter::class)->merge($parts->first());

    expect(app(RecurringCharges::class)->for($this->user, $this->spaceId))->toEqual(freshRecurringCharges($this->user, $this->spaceId))
        ->and(recurringChargeTransactionIds($this->user, $this->spaceId))->toContain($gym->id);
});

it('keeps them when a split or a merge fails validation or rolls back', function (Closure $write, string $exception) {
    $gym = novemberGym($this->checking);
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);

    expect(fn () => $write($gym))->toThrow($exception);

    expect($gym->fresh()->trashed())->toBeFalse()
        ->and(Transaction::query()->where('split_parent_id', $gym->id)->count())->toBe(0)
        ->and(recurringChargeNames($this->user))->toBe(['Mapfre', 'Basic Fit', 'Netflix']);
})->with([
    'parts that do not add up' => [fn (Transaction $gym) => app(TransactionSplitter::class)->split($gym, [['amount' => -3000], ['amount' => -1000]]), ValidationException::class],
    'a split that rolls back' => [function (Transaction $gym): void {
        Transaction::creating(fn (): never => throw new RuntimeException('The write failed.'));
        app(TransactionSplitter::class)->split($gym, [['amount' => -3000], ['amount' => -1500]]);
    }, RuntimeException::class],
    'a merge of a payment that is not split' => [fn (Transaction $gym) => app(TransactionSplitter::class)->merge($gym), ValidationException::class],
]);

it('forgets them once a split or a merge has committed, even when reassigning its budgets then throws', function (Closure $prepare, bool $trashed) {
    $gym = novemberGym($this->checking);
    $write = $prepare($gym);
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);
    Queue::before(function (JobProcessing $event): void {
        if ($event->job->resolveName() === ReassignTransactionsToBudgets::class) {
            throw new RuntimeException('The budget queue is down.');
        }
    });

    expect($write)->toThrow(RuntimeException::class, 'The budget queue is down.');

    expect($gym->fresh()->trashed())->toBe($trashed)
        ->and(app(RecurringCharges::class)->for($this->user, $this->spaceId))->toEqual(freshRecurringCharges($this->user, $this->spaceId))
        ->and(recurringChargeNames($this->user))->toContain('Spotify');
})->with([
    'a split' => [fn (Transaction $gym): Closure => fn () => app(TransactionSplitter::class)->split($gym, [['amount' => -3000], ['amount' => -1500]]), true],
    'a merge' => [function (Transaction $gym): Closure {
        $part = app(TransactionSplitter::class)->split($gym, [['amount' => -3000], ['amount' => -1500]])->first();

        return fn () => app(TransactionSplitter::class)->merge($part);
    }, false],
]);

it('forgets them once an archive has committed, even when disconnecting the bank then throws', function () {
    $connection = BankingConnection::factory()->create(['user_id' => $this->user->id]);
    $joint = Account::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Joint',
        'type' => AccountType::Checking,
        'currency_code' => 'EUR',
        'banking_connection_id' => $connection->id,
        'external_account_id' => 'ext-1',
    ]);
    bookSpotify($joint, $this->leisure);
    expect(recurringChargeNames($this->user))->toContain('Spotify');
    $this->mock(DisconnectBankingConnection::class, fn (MockInterface $mock) => $mock->shouldReceive('handle')->once()->andThrow(new RuntimeException('The bank could not be disconnected.')));

    expect(fn () => app(SetAccountArchived::class)->handle($joint, true))->toThrow(RuntimeException::class, 'The bank could not be disconnected.');

    expect($joint->fresh()->archived_at)->not->toBeNull()
        ->and(app(RecurringCharges::class)->for($this->user, $this->spaceId))->toEqual(freshRecurringCharges($this->user, $this->spaceId))
        ->and(recurringChargeNames($this->user))->toBe(['Mapfre', 'Basic Fit', 'Netflix']);
});

dataset('an archive, a split and a merge', [
    'an archive' => [fn ($test): array => [
        fn () => app(SetAccountArchived::class)->handle($test->checking, true),
        fn (): bool => $test->checking->fresh()->archived_at !== null,
    ]],
    'a split' => [function ($test): array {
        $gym = novemberGym($test->checking);

        return [
            fn () => app(TransactionSplitter::class)->split($gym, [['amount' => -3000], ['amount' => -1500]]),
            fn (): bool => $gym->fresh()->trashed(),
        ];
    }],
    'a merge' => [function ($test): array {
        $gym = novemberGym($test->checking);
        $part = app(TransactionSplitter::class)->split($gym, [['amount' => -3000], ['amount' => -1500]])->first();

        return [
            fn () => app(TransactionSplitter::class)->merge($part),
            fn (): bool => ! $gym->fresh()->trashed(),
        ];
    }],
]);

it('keeps them when the transaction a caller opened around an archive, a split or a merge rolls back', function (Closure $prepare) {
    [$write, $written] = $prepare($this);
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);

    DB::beginTransaction();
    $write();

    expect($written())->toBeTrue();

    DB::rollBack();

    expect($written())->toBeFalse()
        ->and(recurringChargeNames($this->user))->toBe(['Mapfre', 'Basic Fit', 'Netflix']);
})->with('an archive, a split and a merge');

it('forgets them only once the transaction a caller opened around an archive, a split or a merge commits', function (Closure $prepare) {
    [$write, $written] = $prepare($this);
    recurringChargeNames($this->user);
    bookSpotify($this->checking, $this->leisure);

    DB::beginTransaction();
    $write();

    expect($written())->toBeTrue()
        ->and(recurringChargeNames($this->user))->toBe(['Mapfre', 'Basic Fit', 'Netflix']);

    DB::commit();

    expect($written())->toBeTrue()
        ->and(app(RecurringCharges::class)->for($this->user, $this->spaceId))->toEqual(freshRecurringCharges($this->user, $this->spaceId))
        ->and(recurringChargeNames($this->user))->not->toBe(['Mapfre', 'Basic Fit', 'Netflix']);
})->with('an archive, a split and a merge');

it('forgets the charges of the payment\'s owner when another member of the shared space splits it and merges it back through MCP', function () {
    $owner = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'paywall_seen_at' => now()]);
    $household = Space::factory()->create(['owner_id' => $owner->id, 'personal' => false]);
    $owner->forceFill(['current_space_id' => $household->id])->save();
    [$checking] = recurringChargesHistory($owner);
    $household->members()->attach($this->user->id, ['id' => (string) Str::uuid(), 'role' => 'member']);
    $gym = novemberGym($checking);

    expect($gym->space_id)->toBe($household->id)
        ->and(recurringChargeTransactionIds($owner, $household->id))->toContain($gym->id);

    $this->user->withAccessToken($this->user->createToken('mcp', ['mcp:read', 'mcp:write'])->accessToken);
    $split = mcpPayload(WhisperMoneyServer::actingAs($this->user)->tool(SplitTransaction::class, [
        'transaction_id' => $gym->id,
        'space' => $household->id,
        'splits' => [['amount' => -3000], ['amount' => -1500]],
    ])->assertOk());
    $partIds = array_column($split['parts'], 'id');

    expect(app(RecurringCharges::class)->for($owner, $household->id))->toEqual(freshRecurringCharges($owner, $household->id))
        ->and(recurringChargeTransactionIds($owner, $household->id))->toContain(...$partIds);

    WhisperMoneyServer::actingAs($this->user)->tool(MergeTransactionSplits::class, ['transaction_id' => $partIds[0], 'space' => $household->id])->assertOk();

    expect(app(RecurringCharges::class)->for($owner, $household->id))->toEqual(freshRecurringCharges($owner, $household->id))
        ->and(recurringChargeTransactionIds($owner, $household->id))->toContain($gym->id);
});

/*
 * Sync adaptation: what is kept is the fork's RecurringCharge field for
 * field (no `categoryId`), and it never holds ciphertext or an account name.
 * A charge's name is the creditor name the bank gave or, without one, the
 * description when it is readable; a description encrypted on the owner's
 * device leaves it empty, for the client to label.
 */
it('keeps the fork\'s fields only, with no ciphertext and no account name', function () {
    $owner = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'paywall_seen_at' => now()]);
    $encrypted = Account::factory()->create(['user_id' => $owner->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR', 'name' => 'U2FsdGVkX1+cipherAccount==', 'name_iv' => 'iv-account']);
    $plain = Account::factory()->create(['user_id' => $owner->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR', 'name' => 'Cuenta Nomina']);
    foreach (['2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11'] as $month) {
        forecastCharge($encrypted, "{$month}-02", -4500, 'U2FsdGVkX1+cipherGym==', null, ['description_iv' => 'iv-gym', 'creditor_name' => null]);
        forecastCharge($encrypted, "{$month}-05", -1599, 'U2FsdGVkX1+cipherNetflix==', null, ['description_iv' => 'iv-netflix', 'creditor_name' => 'Netflix']);
        forecastCharge($plain, "{$month}-08", -1099, 'SPOTIFY P1234', null, ['creditor_name' => null]);
    }
    $spaceId = $owner->activeSpace()->id;

    app(RecurringCharges::class)->for($owner, $spaceId);
    $kept = Cache::get("forecast:recurring-charges:v1:{$owner->id}:{$spaceId}");

    expect($kept)->toHaveCount(3)
        ->and(array_map(fn (array $charge): array => array_keys($charge), $kept))->each->toBe(['key', 'name', 'accountId', 'currencyCode', 'frequency', 'amount', 'monthly', 'yearly', 'lastChargedOn', 'nextChargeOn', 'transactionIds'])
        ->and(collect($kept)->pluck('name')->sort()->values()->all())->toBe(['', 'Netflix', 'SPOTIFY P1234'])
        ->and(json_encode($kept))->not->toContain('cipher')
        ->and(json_encode($kept))->not->toContain('U2FsdGVkX1')
        ->and(json_encode($kept))->not->toContain('Cuenta Nomina');
});

/*
 * Sync adaptation: moving a charge and marking charges seen look their keys
 * up among the kept charges, the ones the panel just showed, without running
 * the detector again, and still act on no key that is not the user's.
 */
it('reads the kept charges for a move and a "seen" right after the panel loads, and still acts on no key of another user', function () {
    $other = User::factory()->onboarded()->create(['currency_code' => 'EUR', 'paywall_seen_at' => now()]);
    recurringChargesHistory($other);
    $foreign = app(RecurringCharges::class)->for($other, $other->activeSpace()->id)[0]->key;

    $this->actingAs($this->user)->get(route('transactions.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->loadDeferredProps('recurring-charges', fn (AssertableInertia $reload) => $reload->has('recurringCharges.charges', 3)));
    $own = app(RecurringCharges::class)->for($this->user, $this->spaceId)[0]->key;

    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    // The detector reads the history by date; a request's other reads of
    // `transactions` (whether any row is encrypted) do not.
    $historyReads = function () use (&$queries): array {
        return collect($queries)->filter(fn (string $sql): bool => str_contains($sql, '`transactions`.`transaction_date`'))->values()->all();
    };

    $this->actingAs($this->user)->put(route('forecast.recurring-charges.kinds.update'), ['key' => $own, 'kind' => 'fixed'])->assertRedirect();
    $this->actingAs($this->user)->post(route('forecast.recurring-charges.views.store'), ['keys' => [$own, $foreign]])->assertRedirect();
    $this->actingAs($this->user)->putJson(route('forecast.recurring-charges.kinds.update'), ['key' => $foreign, 'kind' => 'fixed'])->assertNotFound();

    expect($historyReads())->toBe([])
        ->and(ForecastRecurringKind::query()->pluck('charge_key')->all())->toBe([$own])
        ->and(ForecastRecurringView::query()->pluck('charge_key')->all())->toBe([$own]);

    // Forgotten, the same move runs the detector over the history again.
    app(RecurringCharges::class)->forget($this->user, $this->spaceId);
    $this->actingAs($this->user)->put(route('forecast.recurring-charges.kinds.update'), ['key' => $own, 'kind' => 'subscription'])->assertRedirect();

    expect($historyReads())->not->toBe([]);
});
