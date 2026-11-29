<?php

use App\Enums\CategoryType;
use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\BudgetTransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

/*
 * The lines of the fork's earlier split model (`transaction_splits`). A split
 * is made of parts now (TransactionSplitter, tested in SplitTransactionTest)
 * and nothing reads the lines as postings: these pin that a row which still
 * has lines reads as one whole row, and what the lines still guard until the
 * table is dropped.
 */

uses(RefreshDatabase::class);

function splitCategory(Transaction $transaction, CategoryType $type = CategoryType::Expense): Category
{
    return Category::factory()->create([
        'user_id' => $transaction->user_id,
        'space_id' => $transaction->space_id,
        'type' => $type,
    ]);
}

it('persists ordered lines and cascades them with the transaction', function () {
    $transaction = Transaction::factory()->create(['amount' => -10000]);
    $first = splitCategory($transaction);
    $second = splitCategory($transaction);

    TransactionSplit::factory()->create(['transaction_id' => $transaction->id, 'category_id' => $second->id, 'amount' => -4000, 'position' => 1]);
    TransactionSplit::factory()->create(['transaction_id' => $transaction->id, 'category_id' => $first->id, 'amount' => -6000, 'position' => 0]);

    expect($transaction->legacySplitLines()->pluck('amount')->all())->toBe([-6000, -4000])
        ->and($transaction->legacySplitLines->first()->amount)->toBeInt();

    Transaction::withoutEvents(fn () => $transaction->forceDelete());
    expect(TransactionSplit::query()->where('transaction_id', $transaction->id)->count())->toBe(0);
});

it('reads a row that still has lines as one whole row, in its own category', function () {
    fakeCurrencyApi();

    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $account = Account::factory()->create(['user_id' => $user->id, 'currency_code' => 'EUR']);
    $transaction = Transaction::factory()->plaintext()->create([
        'user_id' => $user->id,
        'space_id' => $account->space_id,
        'account_id' => $account->id,
        'amount' => -10000,
        'currency_code' => 'EUR',
        'transaction_date' => now(),
    ]);
    $own = splitCategory($transaction);
    $lineCategory = splitCategory($transaction);
    $transaction->update(['category_id' => $own->id]);
    leaveLegacySplitLines($transaction, [
        ['category_id' => $lineCategory->id, 'amount' => -6000],
        ['category_id' => $lineCategory->id, 'amount' => -4000],
    ]);

    $periodOf = fn (Category $category): BudgetPeriod => BudgetPeriod::factory()->create([
        'budget_id' => Budget::factory()->forCategories($category)->create(['user_id' => $user->id])->id,
        'start_date' => now()->subDay(),
        'end_date' => now()->addDay(),
    ]);
    $ownPeriod = $periodOf($own);
    $linePeriod = $periodOf($lineCategory);
    app(BudgetTransactionService::class)->assignTransaction($transaction->fresh());

    // Listed, filtered and added up by its own category and whole amount.
    $this->actingAs($user)->get(route('transactions.index', ['category_ids' => $lineCategory->id]))
        ->assertInertia(fn ($page) => $page->has('transactions.data', 0));
    $this->actingAs($user)->get(route('transactions.index', ['category_ids' => $own->id]))
        ->assertInertia(fn ($page) => $page
            ->has('transactions.data', 1)
            ->where('transactions.data.0.id', $transaction->id)
            ->where('transactions.data.0.amount', -10000)
            ->missing('transactions.data.0.splits')
            ->missing('transactions.data.0.is_split')
            ->missing('transactions.data.0.split_count'));
    $this->actingAs($user)->getJson('/api/transactions/analysis?'.http_build_query(['category_ids' => $own->id]))
        ->assertOk()
        ->assertJsonPath('summary.expense', 10000)
        ->assertJsonPath('summary.count', 1)
        ->assertJsonPath('largest_expenses.0.category.name', $own->name);
    $this->actingAs($user)->getJson('/api/transactions/analysis?'.http_build_query(['category_ids' => $lineCategory->id]))
        ->assertOk()
        ->assertJsonPath('summary.count', 0);

    // Budgets take it whole, by its own category.
    expect($ownPeriod->budgetTransactions()->sole()->amount)->toBe(10000)
        ->and($linePeriod->budgetTransactions()->count())->toBe(0);

    // And it is edited and split like any other row.
    $this->actingAs($user)->patchJson(route('transactions.update', $transaction), ['category_id' => $lineCategory->id])
        ->assertOk()
        ->assertJsonPath('data.category_id', $lineCategory->id);
    $this->actingAs($user)->postJson(route('transactions.split.store', $transaction), [
        'splits' => [['amount' => -7000], ['amount' => -3000]],
    ])->assertCreated()->assertJsonCount(2, 'data');
});

it('protects the categories lines name from deletion and type changes', function () {
    $transaction = Transaction::factory()->create(['amount' => -10000]);
    $first = splitCategory($transaction);
    $second = splitCategory($transaction);
    leaveLegacySplitLines($transaction, [
        ['category_id' => $first->id, 'amount' => -6000],
        ['category_id' => $second->id, 'amount' => -4000],
    ]);

    expect(fn () => $first->delete())->toThrow(ValidationException::class)
        ->and(fn () => $first->update(['type' => CategoryType::Income]))->toThrow(ValidationException::class);

    expect($first->fresh())->not->toBeNull()
        ->and($first->fresh()->type)->toBe(CategoryType::Expense)
        ->and($transaction->legacySplitLines()->count())->toBe(2);
});
