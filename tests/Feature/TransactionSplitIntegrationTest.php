<?php

use App\Contracts\BankingProviderInterface;
use App\Enums\CategoryType;
use App\Events\TransactionCreated;
use App\Events\TransactionDeleted;
use App\Features\TransactionSplitting;
use App\Models\Account;
use App\Models\BankingConnection;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ai\UncategorizedTransactionMatcher;
use App\Services\Banking\TransactionDescriptionFormatter;
use App\Services\Banking\TransactionSyncService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Pennant\Feature;

uses(RefreshDatabase::class);

/** @return array{0: User, 1: Account, 2: Transaction, 3: Category, 4: Category} */
function splitIntegrationFixture(array $transactionAttributes = []): array
{
    $user = User::factory()->onboarded()->create();
    $account = Account::factory()->create(['user_id' => $user->id]);
    $transaction = Transaction::factory()->plaintext()->create([
        'user_id' => $user->id,
        'space_id' => $account->space_id,
        'account_id' => $account->id,
        'category_id' => null,
        'amount' => -10000,
        ...$transactionAttributes,
    ]);
    $food = Category::factory()->create([
        'user_id' => $user->id,
        'space_id' => $transaction->space_id,
        'type' => CategoryType::Expense,
    ]);
    $home = Category::factory()->create([
        'user_id' => $user->id,
        'space_id' => $transaction->space_id,
        'type' => CategoryType::Expense,
    ]);

    return [$user, $account, $transaction, $food, $home];
}

/**
 * Split the fixture's transaction into a part of -6000 in $first and one of
 * -4000 in $second.
 *
 * @return array{0: Transaction, 1: Transaction}
 */
function makeIntegrationSplit(Transaction $transaction, Category $first, Category $second): array
{
    return splitIntoParts($transaction, [
        ['category_id' => $first->id, 'amount' => -6000],
        ['category_id' => $second->id, 'amount' => -4000],
    ])->all();
}

// Transaction CRUD ignores a `splits` payload: a split is made of parts
// through its own endpoint.
it('creates, serializes, splits, and merges through transaction CRUD and the split endpoint', function () {
    [$user, $account, , $food, $home] = splitIntegrationFixture();

    $created = $this->actingAs($user)->postJson(route('transactions.store'), [
        'account_id' => $account->id,
        'description' => 'Split purchase',
        'transaction_date' => '2026-07-18',
        'amount' => -10000,
        'currency_code' => 'EUR',
        'source' => 'manually_created',
        'splits' => [
            ['category_id' => $food->id, 'amount' => -6000],
            ['category_id' => $home->id, 'amount' => -4000],
        ],
    ])->assertCreated()
        ->assertJsonPath('data.category_id', null)
        ->assertJsonMissingPath('data.splits')
        ->assertJsonMissingPath('data.is_split')
        ->assertJsonMissingPath('data.split_count');

    $transaction = Transaction::query()->findOrFail($created->json('data.id'));

    $this->actingAs($user)->patchJson(route('transactions.update', $transaction), [
        'description' => 'Still one row',
        'splits' => [
            ['category_id' => $food->id, 'amount' => -2500],
            ['category_id' => $home->id, 'amount' => -7500],
        ],
    ])->assertOk()->assertJsonMissingPath('data.splits');

    expect($transaction->legacySplitLines()->count())->toBe(0)
        ->and(Transaction::query()->where('split_parent_id', $transaction->id)->count())->toBe(0);

    $parts = $this->actingAs($user)->postJson(route('transactions.split.store', $transaction), [
        'splits' => [
            ['category_id' => $food->id, 'amount' => -2500],
            ['category_id' => $home->id, 'amount' => -7500],
        ],
    ])->assertCreated()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.split_parent_id', $transaction->id)
        ->assertJsonPath('data.1.amount', -7500);

    $this->actingAs($user)->deleteJson(route('transactions.split.destroy', $parts->json('data.0.id')))
        ->assertOk()
        ->assertJsonPath('data.id', $transaction->id)
        ->assertJsonPath('data.amount', -10000);
});

it('emits one complete event per part and one for the original after a split', function () {
    [$user, , $transaction, $food, $home] = splitIntegrationFixture();
    $observed = [];
    Event::listen(TransactionCreated::class, function (TransactionCreated $event) use (&$observed): void {
        $observed[] = ['created', $event->transaction->split_parent_id, $event->transaction->amount];
    });
    Event::listen(TransactionDeleted::class, function (TransactionDeleted $event) use (&$observed): void {
        $observed[] = ['deleted', $event->transaction->id, $event->transaction->amount];
    });
    Event::listen(TransactionUpdated::class, function (TransactionUpdated $event) use (&$observed): void {
        $observed[] = ['updated', $event->transaction->id, $event->transaction->amount];
    });

    $this->actingAs($user)->postJson(route('transactions.split.store', $transaction), [
        'splits' => [
            ['category_id' => $food->id, 'amount' => -7000],
            ['category_id' => $home->id, 'amount' => -3000],
        ],
    ])->assertCreated();

    expect($observed)->toBe([
        ['created', $transaction->id, -7000],
        ['created', $transaction->id, -3000],
        ['deleted', $transaction->id, -10000],
    ]);
});

it('blocks split creation while the flag is off but still allows merging', function () {
    [$user, , $transaction, $food, $home] = splitIntegrationFixture();
    $lines = [
        ['category_id' => $food->id, 'amount' => -6000],
        ['category_id' => $home->id, 'amount' => -4000],
    ];
    $part = $this->actingAs($user)->postJson(route('transactions.split.store', $transaction), ['splits' => $lines])
        ->assertCreated()
        ->json('data.0.id');

    Feature::for($user)->deactivate(TransactionSplitting::class);

    $other = Transaction::factory()->plaintext()->create([
        'user_id' => $user->id,
        'space_id' => $transaction->space_id,
        'account_id' => $transaction->account_id,
        'category_id' => null,
        'amount' => -10000,
    ]);

    $this->actingAs($user)->postJson(route('transactions.split.store', $other), ['splits' => $lines])
        ->assertForbidden();

    $this->actingAs($user)->deleteJson(route('transactions.split.destroy', $part))
        ->assertOk()
        ->assertJsonPath('data.id', $transaction->id);

    expect(Transaction::query()->where('split_parent_id', $other->id)->count())->toBe(0);
});

it('rejects malformed split payloads at the HTTP boundary', function () {
    [$user, , $transaction, $food] = splitIntegrationFixture();
    $stranger = Category::factory()->create();

    $this->actingAs($user)->postJson(route('transactions.split.store', $transaction), [
        'splits' => 'not a list',
    ])->assertUnprocessable()->assertJsonValidationErrors('splits');

    $this->actingAs($user)->postJson(route('transactions.split.store', $transaction), [
        'splits' => [
            ['category_id' => $food->id],
            ['category_id' => $stranger->id, 'amount' => -4000],
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors(['splits.0.amount', 'splits.1.category_id']);

    expect(Transaction::query()->find($transaction->id))->not->toBeNull()
        ->and(Transaction::query()->where('split_parent_id', $transaction->id)->count())->toBe(0);
});

it('lists each part under its own category, never as uncategorized, and a bulk category change moves it', function () {
    fakeCurrencyApi();

    [$user, , $transaction, $food, $home] = splitIntegrationFixture();
    [$foodPart, $homePart] = makeIntegrationSplit($transaction, $food, $home);

    $this->actingAs($user)->get(route('transactions.index', ['category_ids' => $food->id]))
        ->assertInertia(fn ($page) => $page
            ->has('transactions.data', 1)
            ->where('transactions.data.0.id', $foodPart->id)
            ->where('transactions.data.0.amount', -6000));

    $this->actingAs($user)->get(route('transactions.index', ['category_ids' => 'uncategorized']))
        ->assertInertia(fn ($page) => $page->has('transactions.data', 0));

    $this->actingAs($user)->patchJson('/transactions/bulk', [
        'transaction_ids' => [$foodPart->id],
        'category_id' => $home->id,
    ])->assertOk()
        ->assertJsonPath('updated_count', 1)
        ->assertJsonMissingPath('skipped_split_count');

    expect($foodPart->refresh()->category_id)->toBe($home->id)
        ->and($homePart->refresh()->category_id)->toBe($home->id)
        ->and($foodPart->amount)->toBe(-6000);
});

it('reports only rows actually changed by a bulk category update', function () {
    [$user, , $transaction, $food] = splitIntegrationFixture([
        'category_id' => null,
    ]);
    $transaction->update([
        'category_id' => $food->id,
        'category_source' => 'manual',
    ]);

    $this->actingAs($user)->patchJson('/transactions/bulk', [
        'transaction_ids' => [$transaction->id],
        'category_id' => $food->id,
    ])->assertOk()
        ->assertJsonPath('updated_count', 0);
});

it('builds authoritative bulk records before releasing row locks', function () {
    [$user, , $transaction, $food] = splitIntegrationFixture();
    $baselineTransactionLevel = DB::transactionLevel();
    $authoritativeQueryLevels = [];

    DB::listen(function (QueryExecuted $query) use ($transaction, &$authoritativeQueryLevels): void {
        // Scoped to the user-filtered read: the bulk update also queues a
        // budget reassignment, whose own pass over `transactions` runs after
        // the locks are released, as it should.
        if (
            str_contains($query->sql, 'from `transactions`')
            && str_contains($query->sql, '`user_id` = ?')
            && ! str_contains($query->sql, 'for update')
            && in_array($transaction->id, $query->bindings, true)
        ) {
            $authoritativeQueryLevels[] = DB::transactionLevel();
        }
    });

    $this->actingAs($user)->patchJson('/transactions/bulk', [
        'transaction_ids' => [$transaction->id],
        'category_id' => $food->id,
    ])->assertOk()->assertJsonCount(1, 'transactions');

    expect($authoritativeQueryLevels)->not->toBeEmpty()
        ->and(collect($authoritativeQueryLevels)->every(
            fn (int $level): bool => $level > $baselineTransactionLevel,
        ))->toBeTrue();
});

it('hands the parts to the incremental sync, not the original, and leaves nothing for the AI to categorize', function () {
    [$user, , $transaction, $food, $home] = splitIntegrationFixture();
    [$foodPart, $homePart] = makeIntegrationSplit($transaction, $food, $home);

    $rows = $this->actingAs($user)->getJson('/api/sync/transactions')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonMissingPath('data.0.splits')
        ->assertJsonMissingPath('data.0.is_split')
        ->collect('data');

    expect($rows->pluck('id')->sort()->values()->all())->toBe(collect([$foodPart->id, $homePart->id])->sort()->values()->all())
        ->and($rows->pluck('split_parent_id')->unique()->all())->toBe([$transaction->id])
        ->and(app(UncategorizedTransactionMatcher::class)->total($user))->toBe(0);
});

it('does not bring a split original back, or touch its parts, when bank sync sees its duplicate', function () {
    $user = User::factory()->onboarded()->create();
    $connection = BankingConnection::factory()->create(['user_id' => $user->id]);
    $account = Account::factory()->connected()->create([
        'user_id' => $user->id,
        'banking_connection_id' => $connection->id,
        'external_account_id' => 'split-account',
    ]);
    $transaction = Transaction::factory()->enableBanking()->create([
        'user_id' => $user->id,
        'space_id' => $account->space_id,
        'account_id' => $account->id,
        'external_transaction_id' => 'split-bank-transaction',
        'amount' => -10000,
    ]);
    $food = Category::factory()->create(['user_id' => $user->id, 'space_id' => $transaction->space_id, 'type' => CategoryType::Expense]);
    $home = Category::factory()->create(['user_id' => $user->id, 'space_id' => $transaction->space_id, 'type' => CategoryType::Expense]);
    makeIntegrationSplit($transaction, $food, $home);

    $provider = Mockery::mock(BankingProviderInterface::class);
    $provider->shouldReceive('getTransactions')->once()->andReturn([
        'transactions' => [[
            'transaction_id' => 'split-bank-transaction',
            'transaction_amount' => ['amount' => '999.00', 'currency' => 'EUR'],
            'credit_debit_indicator' => 'DBIT',
            'booking_date' => '2026-07-18',
            'remittance_information' => ['Duplicate changed upstream'],
        ]],
        'continuation_key' => null,
    ]);

    $created = (new TransactionSyncService(
        $provider,
        new TransactionDescriptionFormatter,
    ))->sync($account, '2026-07-01', '2026-07-31');

    expect($created)->toBe(0)
        ->and(Transaction::query()->where('account_id', $account->id)->orderBy('amount')->pluck('amount')->all())->toBe([-6000, -4000])
        ->and(Transaction::onlyTrashed()->findOrFail($transaction->id)->amount)->toBe(-10000)
        ->and(Transaction::query()->where('split_parent_id', $transaction->id)->count())->toBe(2);
});

it('gives each category budget the part filed under it', function () {
    fakeCurrencyApi();

    [$user, , $transaction, $food, $home] = splitIntegrationFixture([
        'transaction_date' => now(),
    ]);
    $foodBudget = Budget::factory()->forCategories($food)->create(['user_id' => $user->id]);
    $homeBudget = Budget::factory()->forCategories($home)->create(['user_id' => $user->id]);
    $foodPeriod = BudgetPeriod::factory()->create([
        'budget_id' => $foodBudget->id,
        'start_date' => now()->subDay(),
        'end_date' => now()->addDay(),
    ]);
    $homePeriod = BudgetPeriod::factory()->create([
        'budget_id' => $homeBudget->id,
        'start_date' => now()->subDay(),
        'end_date' => now()->addDay(),
    ]);

    [$foodPart, $homePart] = makeIntegrationSplit($transaction, $food, $home);

    expect($foodPeriod->budgetTransactions()->sole()->only(['transaction_id', 'amount']))->toBe(['transaction_id' => $foodPart->id, 'amount' => 6000])
        ->and($homePeriod->budgetTransactions()->sole()->only(['transaction_id', 'amount']))->toBe(['transaction_id' => $homePart->id, 'amount' => 4000]);
});

it('counts only the part in the category in category-filtered analysis', function () {
    [$user, , $transaction, $food, $home] = splitIntegrationFixture([
        'transaction_date' => '2026-07-18',
        'currency_code' => 'USD',
    ]);
    $user->update(['currency_code' => 'USD']);
    makeIntegrationSplit($transaction, $food, $home);

    $this->actingAs($user)->getJson('/api/transactions/analysis?'.http_build_query([
        'category_ids' => $food->id,
    ]))->assertOk()
        ->assertJsonPath('summary.expense', 6000)
        ->assertJsonPath('summary.count', 1)
        ->assertJsonPath('by_category.0.amount', 6000)
        ->assertJsonCount(1, 'largest_expenses')
        ->assertJsonPath('largest_expenses.0.amount', 6000)
        ->assertJsonPath('largest_expenses.0.category.name', $food->name);
});

it('keeps a part in a subcategory when analysis filters by the parent category', function () {
    [$user, , $transaction, $food, $home] = splitIntegrationFixture([
        'transaction_date' => '2026-07-18',
        'currency_code' => 'USD',
    ]);
    $user->update(['currency_code' => 'USD']);
    $groceries = Category::factory()->childOf($food)->create([
        'user_id' => $user->id,
        'space_id' => $transaction->space_id,
    ]);
    splitIntoParts($transaction, [
        ['category_id' => $groceries->id, 'amount' => -6000],
        ['category_id' => $home->id, 'amount' => -4000],
    ]);

    // Filtering by a parent drills the breakdown into its children (#875), so
    // the part is reported under Groceries rather than rolled up into Food.
    // What matters here is that it survives the filter at all: the other part
    // sits outside the subtree and is not listed.
    $this->actingAs($user)->getJson('/api/transactions/analysis?'.http_build_query([
        'category_ids' => $food->id,
    ]))->assertOk()
        ->assertJsonPath('summary.expense', 6000)
        ->assertJsonPath('summary.count', 1)
        ->assertJsonPath('by_category.0.category_id', $groceries->id)
        ->assertJsonPath('by_category.0.amount', 6000);
});
