<?php

use App\Enums\CategoryType;
use App\Jobs\ReassignTransactionsToBudgets;
use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\BudgetTransaction;
use App\Models\Category;
use App\Models\Label;
use App\Models\Space;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BudgetNotificationService;
use App\Services\Budgets\BudgetAssignmentLookups;
use App\Services\BudgetTransactionService;
use App\Services\CategoryTree;
use App\Services\TransactionSplitter;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->service = app(BudgetTransactionService::class);
    $this->user = User::factory()->create();
});

test('assignHistoricalTransactionsToPeriod returns correct count', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);

    // Create 5 historical transactions
    for ($i = 0; $i < 5; $i++) {
        Transaction::factory()->forUser($this->user)->create([
            'user_id' => $this->user->id,
            'category_id' => $category->id,
            'transaction_date' => now()->subDays($i + 1),
            'amount' => -1000,
        ]);
    }

    $budget = Budget::factory()->forCategories($category)->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $count = $this->service->assignHistoricalTransactionsToPeriod($period);

    expect($count)->toBe(5);
});

test('assignHistoricalTransactionsToPeriod handles empty results', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);

    $budget = Budget::factory()->forCategories($category)->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    // No transactions created
    $count = $this->service->assignHistoricalTransactionsToPeriod($period);

    expect($count)->toBe(0);
});

test('assignHistoricalTransactionsToPeriod processes large batches', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);

    // Create 1000 historical transactions
    $transactions = collect();
    for ($i = 0; $i < 1000; $i++) {
        $transactions->push([
            'user_id' => $this->user->id,
            'category_id' => $category->id,
            'transaction_date' => now()->subDays(rand(1, 25)),
            'amount' => -rand(100, 10000),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // Insert in batches
    Transaction::insert($transactions->toArray());

    $budget = Budget::factory()->forCategories($category)->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $count = $this->service->assignHistoricalTransactionsToPeriod($period);

    expect($count)->toBe(1000);
})->skip('Run only when testing performance with large datasets');

test('assignHistoricalTransactionsToPeriod excludes transactions outside date range', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);

    // Create transactions outside period
    Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subMonths(6),
        'amount' => -1000,
    ]);

    Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->addMonths(6),
        'amount' => -1000,
    ]);

    // Create transaction inside period
    Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -1000,
    ]);

    $budget = Budget::factory()->forCategories($category)->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $count = $this->service->assignHistoricalTransactionsToPeriod($period);

    expect($count)->toBe(1);
});

test('assignHistoricalTransactionsToPeriod works with category-based budgets', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);
    $otherCategory = Category::factory()->create(['user_id' => $this->user->id]);

    // Create transaction with matching category
    Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -1000,
    ]);

    // Create transaction with non-matching category
    Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $otherCategory->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -1000,
    ]);

    $budget = Budget::factory()->forCategories($category)->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $count = $this->service->assignHistoricalTransactionsToPeriod($period);

    expect($count)->toBe(1);
});

test('assignHistoricalTransactionsToPeriod works with label-based budgets', function () {
    $label = Label::factory()->create(['user_id' => $this->user->id]);
    $otherLabel = Label::factory()->create(['user_id' => $this->user->id]);

    // Create transaction with matching label
    $transaction1 = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -1000,
    ]);
    $transaction1->labels()->attach($label->id);

    // Create transaction with non-matching label
    $transaction2 = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -1000,
    ]);
    $transaction2->labels()->attach($otherLabel->id);

    $budget = Budget::factory()->forLabels($label)->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $count = $this->service->assignHistoricalTransactionsToPeriod($period);

    expect($count)->toBe(1);
});

test('assignHistoricalTransactionsToPeriod works with transactions having multiple labels', function () {
    $targetLabel = Label::factory()->create(['user_id' => $this->user->id]);
    $otherLabel1 = Label::factory()->create(['user_id' => $this->user->id]);
    $otherLabel2 = Label::factory()->create(['user_id' => $this->user->id]);

    // Create transaction with multiple labels, including the target one
    $transaction = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -1000,
    ]);
    $transaction->labels()->attach([$targetLabel->id, $otherLabel1->id, $otherLabel2->id]);

    $budget = Budget::factory()->forLabels($targetLabel)->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $count = $this->service->assignHistoricalTransactionsToPeriod($period);

    expect($count)->toBe(1);
});

test('assignHistoricalTransactionsToPeriod stores negated transaction amount for expenses', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);

    Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -5000, // Expense (negative)
    ]);

    $budget = Budget::factory()->forCategories($category)->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $this->service->assignHistoricalTransactionsToPeriod($period);

    $budgetTransaction = $period->budgetTransactions()->first();

    expect($budgetTransaction->amount)->toBe(5000); // -(-5000) = 5000, adds to spending
});

test('assignHistoricalTransactionsToPeriod stores refund as negative amount', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);

    Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(5),
        'amount' => 1000, // Refund (positive)
    ]);

    $budget = Budget::factory()->forCategories($category)->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $this->service->assignHistoricalTransactionsToPeriod($period);

    $budgetTransaction = $period->budgetTransactions()->first();

    expect($budgetTransaction->amount)->toBe(-1000); // -(+1000) = -1000, reduces spending
});

test('budget spending correctly reflects mix of expenses and refunds', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);

    // $50 expense
    Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -5000,
    ]);

    // $10 refund
    Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(3),
        'amount' => 1000,
    ]);

    $budget = Budget::factory()->forCategories($category)->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
        'allocated_amount' => 10000,
    ]);

    $this->service->assignHistoricalTransactionsToPeriod($period);

    // Net spending should be $40 (5000 - 1000 = 4000)
    $totalSpent = (int) $period->budgetTransactions()->sum('amount');
    expect($totalSpent)->toBe(4000);
});

test('assignTransaction stores refund as negative budget transaction amount', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);

    $budget = Budget::factory()->forCategories($category)->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    // Create a refund transaction
    $refund = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(2),
        'amount' => 2000, // positive = refund
    ]);

    $this->service->assignTransaction($refund);

    $budgetTransaction = $period->budgetTransactions()->first();
    expect($budgetTransaction->amount)->toBe(-2000);
});

test('assignHistoricalTransactionsToPeriod only assigns to correct user', function () {
    $user1 = User::factory()->create();
    $user2 = User::factory()->create();

    $category = Category::factory()->create(['user_id' => $user1->id]);

    // Create transaction for user2
    Transaction::factory()->forUser($user2)->create([
        'user_id' => $user2->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -1000,
    ]);

    // Create transaction for user1
    Transaction::factory()->forUser($user1)->create([
        'user_id' => $user1->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -1000,
    ]);

    $budget = Budget::factory()->forCategories($category)->create([
        'user_id' => $user1->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $count = $this->service->assignHistoricalTransactionsToPeriod($period);

    // Should only assign user1's transaction
    expect($count)->toBe(1);
});

test('assignTransaction is idempotent when called twice (regression for PHP-LARAVEL-A)', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);

    $budget = Budget::factory()->forCategories($category)->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $transaction = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(2),
        'amount' => -1500,
    ]);

    $this->service->assignTransaction($transaction);
    $this->service->assignTransaction($transaction);

    expect($period->budgetTransactions()->count())->toBe(1)
        ->and((int) $period->budgetTransactions()->first()->amount)->toBe(1500);
});

test('assignTransaction retries deadlocks during reconciliation (regression for PHP-LARAVEL-D)', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);

    $budget = Budget::factory()->forCategories($category)->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $transaction = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(2),
        'amount' => -1500,
    ]);

    $databaseManager = DB::getFacadeRoot();

    DB::shouldReceive('transaction')
        ->once()
        ->withArgs(fn ($callback, $attempts) => $callback instanceof Closure && $attempts === 5)
        ->andReturnUsing(fn ($callback, $attempts) => $databaseManager->transaction($callback, $attempts));

    $this->service->assignTransaction($transaction);

    expect($period->budgetTransactions()->count())->toBe(1)
        ->and((int) $period->budgetTransactions()->first()->amount)->toBe(1500);
});

test('assignTransaction preserves archived budget snapshots when category changes', function () {
    $oldCategory = Category::factory()->create(['user_id' => $this->user->id]);
    $newCategory = Category::factory()->create(['user_id' => $this->user->id]);
    $budget = Budget::factory()->forCategories($oldCategory)->create([
        'user_id' => $this->user->id,
    ]);
    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);
    $transaction = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $oldCategory->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -2000,
    ]);

    $this->service->assignTransaction($transaction);

    $assignment = $period->budgetTransactions()->sole();
    $originalId = $assignment->id;
    $originalAmount = (int) $assignment->amount;

    $budget->update(['archived_at' => now()]);
    $transaction->update(['category_id' => $newCategory->id]);
    $this->service->assignTransaction($transaction);

    $preserved = $period->budgetTransactions()->sole();
    expect($preserved->id)->toBe($originalId)
        ->and((int) $preserved->amount)->toBe($originalAmount);
});

test('assignTransaction removes stale rows when category changes', function () {
    $oldCategory = Category::factory()->create(['user_id' => $this->user->id]);
    $newCategory = Category::factory()->create(['user_id' => $this->user->id]);

    $oldBudget = Budget::factory()->forCategories($oldCategory)->create([
        'user_id' => $this->user->id,
    ]);
    $oldPeriod = BudgetPeriod::factory()->create([
        'budget_id' => $oldBudget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $newBudget = Budget::factory()->forCategories($newCategory)->create([
        'user_id' => $this->user->id,
    ]);
    $newPeriod = BudgetPeriod::factory()->create([
        'budget_id' => $newBudget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $transaction = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $oldCategory->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -2000,
    ]);

    $this->service->assignTransaction($transaction);
    expect($oldPeriod->budgetTransactions()->count())->toBe(1)
        ->and($newPeriod->budgetTransactions()->count())->toBe(0);

    $transaction->update(['category_id' => $newCategory->id]);
    $this->service->assignTransaction($transaction);

    expect($oldPeriod->budgetTransactions()->count())->toBe(0)
        ->and($newPeriod->budgetTransactions()->count())->toBe(1);
});

test('assignTransaction updates amount on existing row when transaction amount changes', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);

    $budget = Budget::factory()->forCategories($category)->create([
        'user_id' => $this->user->id,
    ]);
    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $transaction = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(2),
        'amount' => -1000,
    ]);

    $this->service->assignTransaction($transaction);
    $originalId = $period->budgetTransactions()->first()->id;

    $transaction->update(['amount' => -2500]);
    $this->service->assignTransaction($transaction);

    $budgetTransaction = $period->budgetTransactions()->first();
    expect($period->budgetTransactions()->count())->toBe(1)
        ->and($budgetTransaction->id)->toBe($originalId)
        ->and((int) $budgetTransaction->amount)->toBe(2500);
});

test('assignTransaction leaves table untouched when no budgets match', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);

    $transaction = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(2),
        'amount' => -1000,
    ]);

    $this->service->assignTransaction($transaction);

    expect(BudgetTransaction::query()->count())->toBe(0);
});

test('assignTransaction survives pre-existing duplicate row (regression for PHP-LARAVEL-A/B race)', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);

    $budget = Budget::factory()->forCategories($category)->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $transaction = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -4000,
    ]);

    // Simulate the race: another worker already inserted a row with a stale
    // amount against the (transaction_id, budget_period_id) unique key after
    // the service's internal unassign step would have run.
    BudgetTransaction::where('transaction_id', $transaction->id)->delete();
    BudgetTransaction::create([
        'transaction_id' => $transaction->id,
        'budget_period_id' => $period->id,
        'amount' => 999, // stale amount from the other worker
    ]);

    // Re-run must not throw UniqueConstraintViolationException and must
    // converge the stored amount to the freshly computed value.
    $this->service->assignTransaction($transaction->fresh());

    expect(BudgetTransaction::where('transaction_id', $transaction->id)->count())->toBe(1)
        ->and((int) BudgetTransaction::where('transaction_id', $transaction->id)->value('amount'))->toBe(4000);
});

test('assignHistoricalTransactionsToPeriod reruns converge existing rows without throwing', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);

    $transaction = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -2500,
    ]);

    $budget = Budget::factory()->forCategories($category)->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    // First run creates the row.
    $this->service->assignHistoricalTransactionsToPeriod($period);

    // Tamper with the stored amount to prove the second run converges it
    // via updateOrCreate instead of hitting the unique constraint.
    BudgetTransaction::where('transaction_id', $transaction->id)->update(['amount' => 0]);

    // Second run must not throw on the existing (transaction_id, budget_period_id)
    // unique row and must refresh the amount back to the canonical value.
    $this->service->assignHistoricalTransactionsToPeriod($period);

    expect(BudgetTransaction::where('transaction_id', $transaction->id)->count())->toBe(1)
        ->and((int) BudgetTransaction::where('transaction_id', $transaction->id)->value('amount'))->toBe(2500);
});

test('assignHistoricalTransactionsToPeriod matches transactions across multiple categories', function () {
    $food = Category::factory()->create(['user_id' => $this->user->id]);
    $restaurants = Category::factory()->create(['user_id' => $this->user->id]);
    $unrelated = Category::factory()->create(['user_id' => $this->user->id]);

    foreach ([$food, $restaurants, $unrelated] as $category) {
        Transaction::factory()->forUser($this->user)->create([
            'user_id' => $this->user->id,
            'category_id' => $category->id,
            'transaction_date' => now()->subDays(5),
            'amount' => -1000,
        ]);
    }

    $budget = Budget::factory()->forCategories([$food, $restaurants])->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $count = $this->service->assignHistoricalTransactionsToPeriod($period);

    expect($count)->toBe(2);
});

test('assignHistoricalTransactionsToPeriod pools matches from categories and labels', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);
    $label = Label::factory()->create(['user_id' => $this->user->id]);

    // Matches via category.
    Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -1000,
    ]);

    // Matches via label (different category).
    $labelled = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => Category::factory()->create(['user_id' => $this->user->id])->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -1000,
    ]);
    $labelled->labels()->attach($label->id);

    $budget = Budget::factory()
        ->forCategories($category)
        ->forLabels($label)
        ->create(['user_id' => $this->user->id]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $count = $this->service->assignHistoricalTransactionsToPeriod($period);

    expect($count)->toBe(2);
});

test('assignTransaction matches a budget tracking multiple categories', function () {
    $food = Category::factory()->create(['user_id' => $this->user->id]);
    $restaurants = Category::factory()->create(['user_id' => $this->user->id]);

    $budget = Budget::factory()->forCategories([$food, $restaurants])->create([
        'user_id' => $this->user->id,
    ]);

    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $transaction = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $restaurants->id,
        'transaction_date' => now()->subDays(5),
        'amount' => -1500,
    ]);

    $this->service->assignTransaction($transaction);

    expect(BudgetTransaction::where('transaction_id', $transaction->id)
        ->where('budget_period_id', $period->id)
        ->exists())->toBeTrue();
});

test('a budget tracking a parent category includes child category transactions historically', function () {
    $parent = Category::factory()->create(['user_id' => $this->user->id]);
    $child = Category::factory()->childOf($parent)->create(['user_id' => $this->user->id]);

    Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $parent->id,
        'transaction_date' => now()->subDay(),
        'amount' => -1000,
    ]);
    Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $child->id,
        'transaction_date' => now()->subDay(),
        'amount' => -2000,
    ]);

    $budget = Budget::factory()->forCategories($parent)->create(['user_id' => $this->user->id]);
    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $count = $this->service->assignHistoricalTransactionsToPeriod($period);

    expect($count)->toBe(2);
    expect((int) $period->budgetTransactions()->sum('amount'))->toBe(3000);
});

test('assigning a child category transaction matches a budget tracking the parent', function () {
    $parent = Category::factory()->create(['user_id' => $this->user->id]);
    $child = Category::factory()->childOf($parent)->create(['user_id' => $this->user->id]);

    $budget = Budget::factory()->forCategories($parent)->create(['user_id' => $this->user->id]);
    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);

    $transaction = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $child->id,
        'transaction_date' => now(),
        'amount' => -1500,
    ]);

    $this->service->assignTransaction($transaction);

    expect(BudgetTransaction::where('transaction_id', $transaction->id)
        ->where('budget_period_id', $period->id)
        ->exists())->toBeTrue();
});

test('a budget does not absorb a child category living in another space', function () {
    // Nothing stops a category naming a parent in another space, so expanding a
    // tracked parent must stay inside the budget's own space or the budget
    // starts claiming spending it has no business reading.
    $space = $this->user->personalSpace;
    $otherSpace = Space::factory()->create(['owner_id' => $this->user->id]);

    $parent = Category::factory()->create([
        'user_id' => $this->user->id,
        'space_id' => $space->id,
    ]);
    $sameSpaceChild = Category::factory()->create([
        'user_id' => $this->user->id,
        'space_id' => $space->id,
        'parent_id' => $parent->id,
    ]);
    $otherSpaceChild = Category::factory()->create([
        'user_id' => $this->user->id,
        'space_id' => $otherSpace->id,
        'parent_id' => $parent->id,
    ]);

    $budget = Budget::factory()->create([
        'user_id' => $this->user->id,
        'space_id' => $space->id,
        'is_catch_all' => false,
    ]);
    $budget->categories()->attach($parent->id);
    $period = BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => now()->startOfMonth(),
        'end_date' => now()->endOfMonth(),
        'allocated_amount' => 100000,
    ]);

    $account = Account::factory()->create([
        'user_id' => $this->user->id,
        'space_id' => $space->id,
    ]);
    $mine = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $account->id,
        'category_id' => $sameSpaceChild->id,
        'transaction_date' => now(),
        'amount' => -1500,
    ]);
    $theirs = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $account->id,
        'category_id' => $otherSpaceChild->id,
        'transaction_date' => now(),
        'amount' => -9900,
    ]);

    $this->service->assignHistoricalTransactionsToPeriod($period);

    expect($period->budgetTransactions()->where('transaction_id', $mine->id)->value('amount'))->toBe(1500)
        ->and($period->budgetTransactions()->where('transaction_id', $theirs->id)->exists())->toBeFalse();
});

/**
 * A budget tracking the given category, with one period around today.
 */
function periodTracking(Category $category): BudgetPeriod
{
    return BudgetPeriod::factory()->create([
        'budget_id' => Budget::factory()->forCategories($category)->create(['user_id' => $category->user_id])->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);
}

/**
 * @return array<int, string>
 */
function periodIdsOf(Transaction $transaction): array
{
    return BudgetTransaction::query()
        ->where('transaction_id', $transaction->id)
        ->pluck('budget_period_id')
        ->all();
}

test('reassigning a batch reads the category tree once instead of walking it per transaction', function () {
    $root = Category::factory()->create(['user_id' => $this->user->id]);
    $child = Category::factory()->childOf($root)->create();
    $grandchild = Category::factory()->childOf($child)->create();
    $period = periodTracking($root);

    $transactions = Transaction::factory()->forUser($this->user)->count(5)->create([
        'user_id' => $this->user->id,
        'category_id' => $grandchild->id,
        'transaction_date' => now()->subDays(2),
    ]);

    // Start from no snapshots, so the ones asserted below are the job's own.
    BudgetTransaction::query()->delete();

    $result = countQueries(fn () => (new ReassignTransactionsToBudgets($transactions->modelKeys()))->handle($this->service));

    $categoryTreeQueries = collect($result['queries'])
        ->filter(fn (string $query): bool => (str_contains($query, 'from "categories"') || str_contains($query, 'from `categories`'))
            && str_contains($query, 'parent_id'));

    // One read of the tree for the chunk. Walking it per transaction took one
    // query per level for every row, which is the N+1 Sentry flagged.
    expect($categoryTreeQueries)->toHaveCount(1)
        // A budget on the root still takes in its grandchild's spending.
        ->and($period->budgetTransactions()->pluck('transaction_id')->all())
        ->toEqualCanonicalizing($transactions->modelKeys());
});

test('reassigning a batch reads each user\'s own category tree', function () {
    $otherUser = User::factory()->create();
    $periods = [];
    $transactions = [];

    foreach ([$this->user, $otherUser] as $user) {
        $root = Category::factory()->create(['user_id' => $user->id]);
        $child = Category::factory()->childOf($root)->create();
        $periods[] = periodTracking($root);
        $transactions[] = Transaction::factory()->forUser($user)->create([
            'user_id' => $user->id,
            'category_id' => $child->id,
            'transaction_date' => now()->subDays(2),
        ]);
    }

    BudgetTransaction::query()->delete();

    $result = countQueries(fn () => (new ReassignTransactionsToBudgets(collect($transactions)->pluck('id')->all()))->handle($this->service));

    $categoryTreeQueries = collect($result['queries'])
        ->filter(fn (string $query): bool => (str_contains($query, 'from "categories"') || str_contains($query, 'from `categories`'))
            && str_contains($query, 'parent_id'));

    expect($categoryTreeQueries)->toHaveCount(2)
        ->and(periodIdsOf($transactions[0]))->toBe([$periods[0]->id])
        ->and(periodIdsOf($transactions[1]))->toBe([$periods[1]->id]);
});

test('reassigning a batch stops the category walk at a trashed parent', function () {
    $root = Category::factory()->create(['user_id' => $this->user->id]);
    $child = Category::factory()->childOf($root)->create();
    $grandchild = Category::factory()->childOf($child)->create();
    $period = periodTracking($root);

    $transaction = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $grandchild->id,
        'transaction_date' => now()->subDays(2),
    ]);

    expect(periodIdsOf($transaction))->toBe([$period->id]);

    $child->delete();

    (new ReassignTransactionsToBudgets([$transaction->id]))->handle($this->service);

    // The trashed parent cuts the grandchild off from the root, so the root's
    // budget no longer counts it, exactly as a single assignment decides.
    expect(periodIdsOf($transaction))->toBe([]);
});

test('reassigning a batch sees a category re-parented since the previous batch', function () {
    $food = Category::factory()->create(['user_id' => $this->user->id]);
    $housing = Category::factory()->create(['user_id' => $this->user->id]);
    $groceries = Category::factory()->childOf($food)->create();
    $foodPeriod = periodTracking($food);
    $housingPeriod = periodTracking($housing);

    $transaction = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $groceries->id,
        'transaction_date' => now()->subDays(2),
    ]);

    (new ReassignTransactionsToBudgets([$transaction->id]))->handle($this->service);
    expect(periodIdsOf($transaction))->toBe([$foodPeriod->id]);

    // A mass update fires no model event, so only the next batch can notice.
    Category::query()->whereKey($groceries->id)->update(['parent_id' => $housing->id]);

    // Same service instance: the tree it read for the first batch must not
    // outlive that batch.
    (new ReassignTransactionsToBudgets([$transaction->id]))->handle($this->service);
    expect(periodIdsOf($transaction))->toBe([$housingPeriod->id]);
});

test('assignHistoricalTransactionsToPeriod writes a chunk in bulk instead of one lookup per transaction', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);

    Transaction::factory()->forUser($this->user)->count(5)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(2),
        'amount' => -1000,
    ]);

    $period = periodTracking($category);
    $count = null;

    $result = countQueries(function () use ($period, &$count): void {
        $count = $this->service->assignHistoricalTransactionsToPeriod($period);
    });

    $snapshotQueries = collect($result['queries'])
        ->filter(fn (string $query): bool => str_contains($query, 'budget_transactions'));

    // One lookup of the chunk's existing snapshots and one upsert. Writing them
    // one by one ran a select and an insert per transaction, the N+1 Sentry
    // flagged.
    expect($snapshotQueries)->toHaveCount(2)
        ->and($count)->toBe(5)
        ->and($period->budgetTransactions()->pluck('amount')->all())->toBe([1000, 1000, 1000, 1000, 1000]);
});

test('assignHistoricalTransactionsToPeriod refreshes stale snapshots and only counts the new ones', function () {
    $this->freezeSecond();

    $category = Category::factory()->create(['user_id' => $this->user->id]);
    [$stale, $current, $missing] = collect([-1000, -2000, -3000])
        ->map(fn (int $amount): Transaction => Transaction::factory()->forUser($this->user)->create([
            'user_id' => $this->user->id,
            'category_id' => $category->id,
            'transaction_date' => now()->subDays(2),
            'amount' => $amount,
        ]))
        ->all();

    $period = periodTracking($category);
    $lastWeek = now()->subWeek();
    $staleSnapshot = BudgetTransaction::factory()->create([
        'transaction_id' => $stale->id,
        'budget_period_id' => $period->id,
        'amount' => 1,
        'created_at' => $lastWeek,
        'updated_at' => $lastWeek,
    ]);
    $currentSnapshot = BudgetTransaction::factory()->create([
        'transaction_id' => $current->id,
        'budget_period_id' => $period->id,
        'amount' => 2000,
        'created_at' => $lastWeek,
        'updated_at' => $lastWeek,
    ]);

    $count = $this->service->assignHistoricalTransactionsToPeriod($period);

    $newSnapshot = BudgetTransaction::query()
        ->where('transaction_id', $missing->id)
        ->where('budget_period_id', $period->id)
        ->sole();

    expect($count)->toBe(1)
        ->and($period->budgetTransactions()->count())->toBe(3)
        // A stale amount is refreshed in place, keeping its row.
        ->and($staleSnapshot->fresh()->amount)->toBe(1000)
        ->and($staleSnapshot->fresh()->created_at->equalTo($lastWeek))->toBeTrue()
        ->and($staleSnapshot->fresh()->updated_at->equalTo(now()))->toBeTrue()
        // An up to date one is not written at all, as updateOrCreate() left it.
        ->and($currentSnapshot->fresh()->updated_at->equalTo($lastWeek))->toBeTrue()
        ->and($newSnapshot->amount)->toBe(3000)
        ->and(Str::isUuid($newSnapshot->id))->toBeTrue()
        ->and($newSnapshot->created_at->equalTo(now()))->toBeTrue();
});

test('a batch reads budget periods once per chunk, under its locks, and afresh for the next one', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);
    $transaction = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(2),
    ]);
    $lookups = new BudgetAssignmentLookups(app(CategoryTree::class));

    // Outside a chunk, each call reads the periods again.
    expect($lookups->periodsCovering($transaction))->toBeEmpty();

    $period = periodTracking($category);

    expect($lookups->periodsCovering($transaction)->modelKeys())->toBe([$period->id]);

    // A chunk reads them once, inside the database transaction that locked its
    // rows, for every transaction of the chunk.
    $lookups->readChunk(new EloquentCollection([$transaction]));
    $later = periodTracking($category);

    expect($lookups->periodsCovering($transaction)->modelKeys())->toBe([$period->id]);

    // A budget created by another job while the batch runs: assignment deletes
    // the snapshots of every period it leaves out, so the next chunk must not
    // reuse the read and delete the new period's snapshots.
    $lookups->readChunk(new EloquentCollection([$transaction]));

    expect($lookups->periodsCovering($transaction)->modelKeys())->toEqualCanonicalizing([$period->id, $later->id]);
});

/**
 * How many of the queries start with $prefix, quotes left out: a table read
 * as the main one, not through a subquery.
 *
 * @param  array<int, string>  $queries
 */
function queriesStartingWith(array $queries, string $prefix): int
{
    return collect($queries)
        ->filter(fn (string $query): bool => str_starts_with(str_replace(['`', '"'], '', $query), $prefix))
        ->count();
}

function catchAllPeriodOf(User $user): BudgetPeriod
{
    return BudgetPeriod::factory()->create([
        'budget_id' => Budget::factory()->catchAll()->create(['user_id' => $user->id])->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);
}

test('reassigning a batch reads the budget periods once per owner instead of per transaction', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
    $label = Label::factory()->create(['user_id' => $this->user->id]);
    periodTracking($category);
    catchAllPeriodOf($this->user);

    $countFor = function (int $size) use ($category, $label): array {
        $transactions = Transaction::factory()->forUser($this->user)->count($size)->create([
            'user_id' => $this->user->id,
            'category_id' => $category->id,
            'transaction_date' => now()->subDays(2),
        ]);
        $transactions->each(fn (Transaction $transaction) => $transaction->labels()->attach($label));
        BudgetTransaction::query()->delete();

        $result = countQueries(fn () => (new ReassignTransactionsToBudgets($transactions->modelKeys(), notify: false))->handle($this->service));

        return [
            'periods' => queriesStartingWith($result['queries'], 'select * from budget_periods'),
            'budgets' => queriesStartingWith($result['queries'], 'select * from budgets'),
        ];
    };

    // Both ran once per transaction before, inside its own row lock: the
    // periods covering its date and, for the catch-all, the budgets that
    // could claim it (PHP-LARAVEL-7Q upstream). Now the periods once, and
    // their budgets in the one eager load.
    expect($countFor(3))->toBe(['periods' => 1, 'budgets' => 1])
        ->and($countFor(15))->toBe(['periods' => 1, 'budgets' => 1]);
});

test('reassigning a mixed batch lands every transaction where assigning it alone would', function () {
    $otherUser = User::factory()->create();
    $otherSpace = Space::factory()->create(['owner_id' => $this->user->id]);

    // First user: a parent category budget, a label budget, an archived budget
    // on the same category, one holding a row of an untracked expense, and a
    // catch-all.
    $parent = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
    $child = Category::factory()->childOf($parent)->create(['type' => CategoryType::Expense]);
    $untracked = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
    $label = Label::factory()->create(['user_id' => $this->user->id]);

    $categoryPeriod = periodTracking($parent);
    $labelPeriod = BudgetPeriod::factory()->create([
        'budget_id' => Budget::factory()->forLabels($label)->create(['user_id' => $this->user->id])->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);
    // Archived: takes in nothing new, whatever the date, and keeps what it holds.
    BudgetPeriod::factory()->create([
        'budget_id' => Budget::factory()->forCategories($parent)->create([
            'user_id' => $this->user->id,
            'archived_at' => now()->subDays(5),
        ])->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);
    $holderPeriod = BudgetPeriod::factory()->create([
        'budget_id' => Budget::factory()->forCategories($untracked)->create([
            'user_id' => $this->user->id,
            'archived_at' => now()->subDays(5),
        ])->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);
    $catchAll = catchAllPeriodOf($this->user);

    // A deleted budget on the same category takes in nothing.
    $deletedBudget = Budget::factory()->forCategories($parent)->create(['user_id' => $this->user->id]);
    BudgetPeriod::factory()->create([
        'budget_id' => $deletedBudget->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);
    $deletedBudget->delete();

    // The same user's other space: its own category and budget.
    $otherSpaceCategory = Category::factory()->create(['user_id' => $this->user->id, 'space_id' => $otherSpace->id, 'type' => CategoryType::Expense]);
    $otherSpacePeriod = BudgetPeriod::factory()->create([
        'budget_id' => Budget::factory()->forCategories($otherSpaceCategory)->create(['user_id' => $this->user->id, 'space_id' => $otherSpace->id])->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);
    $otherSpaceAccount = Account::factory()->create(['user_id' => $this->user->id, 'space_id' => $otherSpace->id]);

    // Second user: a label budget whose period ends today.
    $otherCategory = Category::factory()->create(['user_id' => $otherUser->id, 'type' => CategoryType::Expense]);
    $otherLabel = Label::factory()->create(['user_id' => $otherUser->id]);
    $otherPeriod = BudgetPeriod::factory()->create([
        'budget_id' => Budget::factory()->forLabels($otherLabel)->create(['user_id' => $otherUser->id])->id,
        'start_date' => now()->subDays(10),
        'end_date' => now(),
    ]);

    $make = function (User $user, ?Category $category, int $daysAgo, ?Label $label = null, ?Account $account = null): Transaction {
        $transaction = Transaction::factory()->forUser($user)->create([
            'user_id' => $user->id,
            'category_id' => $category?->id,
            'transaction_date' => now()->subDays($daysAgo),
            'amount' => -1000,
            ...($account ? ['account_id' => $account->id, 'space_id' => $account->space_id] : []),
        ]);

        if ($label) {
            $transaction->labels()->attach($label);
        }

        return $transaction;
    };

    $held = $make($this->user, $untracked, 3);

    $expected = [
        // Before, on and after the archive day: only the running budget takes
        // it in (upstream's archived budget still counts what predates the day).
        [$make($this->user, $child, 10), [$categoryPeriod->id]],
        [$make($this->user, $child, 5), [$categoryPeriod->id]],
        [$make($this->user, $child, 2), [$categoryPeriod->id]],
        // Tracked by label and by category at once.
        [$make($this->user, $parent, 2, $label), [$categoryPeriod->id, $labelPeriod->id]],
        // A label claim keeps it out of the catch-all.
        [$make($this->user, $untracked, 2, $label), [$labelPeriod->id]],
        // Nothing claims it: the catch-all absorbs it.
        [$make($this->user, $untracked, 2), [$catchAll->id]],
        // An archived budget holds it: it keeps its row and the catch-all stays out.
        [$held, [$holderPeriod->id]],
        // Outside every period.
        [$make($this->user, $child, 60), []],
        // The other space's budget, and none of this space's.
        [$make($this->user, $otherSpaceCategory, 2, account: $otherSpaceAccount), [$otherSpacePeriod->id]],
        // The other user's label, on its period's last and first days and a day before.
        [$make($otherUser, $otherCategory, 0, $otherLabel), [$otherPeriod->id]],
        [$make($otherUser, $otherCategory, 10, $otherLabel), [$otherPeriod->id]],
        [$make($otherUser, $otherCategory, 11, $otherLabel), []],
        // The other user's category is tracked by no budget of theirs.
        [$make($otherUser, $otherCategory, 2), []],
    ];

    $transactions = collect($expected)->map(fn (array $case): Transaction => $case[0]);
    $reset = function () use ($held, $holderPeriod): void {
        BudgetTransaction::query()->delete();
        BudgetTransaction::factory()->create(['transaction_id' => $held->id, 'budget_period_id' => $holderPeriod->id, 'amount' => 1000]);
    };

    // One transaction at a time.
    $reset();
    $transactions->each(fn (Transaction $transaction) => $this->service->assignTransaction($transaction->fresh(), notify: false));
    $alone = $transactions->mapWithKeys(fn (Transaction $transaction): array => [$transaction->id => periodIdsOf($transaction)]);

    $reset();
    (new ReassignTransactionsToBudgets($transactions->pluck('id')->all(), notify: false))->handle($this->service);

    foreach ($expected as [$transaction, $periodIds]) {
        expect(periodIdsOf($transaction))->toEqualCanonicalizing($periodIds)
            ->and(periodIdsOf($transaction))->toEqualCanonicalizing($alone[$transaction->id]);
    }
});

test('reassigning a batch skips a row trashed or split since it was loaded, and still assigns the rest', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
    $period = periodTracking($category);
    $stalePeriod = periodTracking(Category::factory()->create(['user_id' => $this->user->id]));

    [$trashed, $split, $kept] = Transaction::factory()->forUser($this->user)->count(3)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(2),
        'amount' => -1000,
    ])->all();
    // Creating them assigned them already; start from the row below.
    BudgetTransaction::query()->delete();
    $staleRow = BudgetTransaction::factory()->create(['transaction_id' => $trashed->id, 'budget_period_id' => $stalePeriod->id, 'amount' => 1000]);

    // Loaded by the job, then deleted and split before the batch locks its
    // rows. Deleted quietly: the delete queues its own unassignment, which
    // has not run yet.
    $loaded = Transaction::query()->whereKey([$trashed->id, $split->id, $kept->id])->get();
    $trashed->deleteQuietly();
    app(TransactionSplitter::class)->split($split, [['amount' => -600], ['amount' => -400]]);

    $this->service->assignTransactions($loaded, notify: false);

    expect(periodIdsOf($trashed))->toBe([$stalePeriod->id])
        ->and($staleRow->fresh()->amount)->toBe(1000)
        ->and(periodIdsOf($split))->toBe([])
        ->and(periodIdsOf($kept))->toBe([$period->id]);
});

test('reassigning a batch ignores an archived budget of another space or owner holding one of its rows', function () {
    $otherUser = User::factory()->create();
    $otherSpace = Space::factory()->create(['owner_id' => $this->user->id]);
    $untracked = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
    $catchAll = catchAllPeriodOf($this->user);

    $archivedPeriodOf = fn (User $user, ?Space $space): BudgetPeriod => BudgetPeriod::factory()->create([
        'budget_id' => Budget::factory()->forCategories(Category::factory()->create([
            'user_id' => $user->id,
            'space_id' => $space?->id,
            'type' => CategoryType::Expense,
        ]))->create([
            'user_id' => $user->id,
            'space_id' => $space?->id,
            'archived_at' => now()->subDays(5),
        ])->id,
        'start_date' => now()->subDays(30),
        'end_date' => now()->addDays(30),
    ]);
    $otherSpacePeriod = $archivedPeriodOf($this->user, $otherSpace);
    $otherOwnerPeriod = $archivedPeriodOf($otherUser, null);

    [$heldInOtherSpace, $heldByOtherOwner] = Transaction::factory()->forUser($this->user)->count(2)->create([
        'user_id' => $this->user->id,
        'category_id' => $untracked->id,
        'transaction_date' => now()->subDays(2),
        'amount' => -1000,
    ])->all();

    $reset = function () use ($heldInOtherSpace, $heldByOtherOwner, $otherSpacePeriod, $otherOwnerPeriod): void {
        BudgetTransaction::query()->delete();
        BudgetTransaction::factory()->create(['transaction_id' => $heldInOtherSpace->id, 'budget_period_id' => $otherSpacePeriod->id, 'amount' => 1000]);
        BudgetTransaction::factory()->create(['transaction_id' => $heldByOtherOwner->id, 'budget_period_id' => $otherOwnerPeriod->id, 'amount' => 1000]);
    };

    // Only this space's own archived budgets claim a transaction away from its
    // catch-all, on the chunk's path as on the one-at-a-time one. The foreign
    // rows are left as they are: archived budgets keep what they counted.
    foreach ([
        fn () => (new ReassignTransactionsToBudgets([$heldInOtherSpace->id, $heldByOtherOwner->id], notify: false))->handle($this->service),
        fn () => collect([$heldInOtherSpace, $heldByOtherOwner])->each(fn (Transaction $transaction) => $this->service->assignTransaction($transaction->fresh(), notify: false)),
    ] as $assign) {
        $reset();
        $assign();

        expect(periodIdsOf($heldInOtherSpace))->toEqualCanonicalizing([$otherSpacePeriod->id, $catchAll->id])
            ->and(periodIdsOf($heldByOtherOwner))->toEqualCanonicalizing([$otherOwnerPeriod->id, $catchAll->id]);
    }
});

test('reassigning a batch locks and cleans up its transactions in a fixed number of queries', function () {
    $tracked = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
    $untracked = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Income]);
    $period = periodTracking($tracked);
    $stalePeriod = periodTracking(Category::factory()->create(['user_id' => $this->user->id]));

    $countFor = function (int $size) use ($tracked, $untracked, $period, $stalePeriod): array {
        $transactions = collect(range(1, $size))->map(fn (int $index): Transaction => Transaction::factory()->forUser($this->user)->create([
            'user_id' => $this->user->id,
            'category_id' => $index % 2 === 0 ? $tracked->id : $untracked->id,
            'transaction_date' => now()->subDays(2),
        ]));
        // Creating them assigned them already; start from the rows below.
        BudgetTransaction::query()->delete();

        // Every transaction holds a stale snapshot, half of them a current one too.
        $transactions->each(function (Transaction $transaction, int $index) use ($period, $stalePeriod): void {
            BudgetTransaction::factory()->create(['transaction_id' => $transaction->id, 'budget_period_id' => $stalePeriod->id]);

            if ($index % 4 === 1) {
                BudgetTransaction::factory()->create(['transaction_id' => $transaction->id, 'budget_period_id' => $period->id]);
            }
        });

        $queries = countQueries(fn () => (new ReassignTransactionsToBudgets($transactions->pluck('id')->all(), notify: false))->handle($this->service))['queries'];

        return [
            'locks' => collect($queries)->filter(fn (string $query): bool => str_contains($query, 'for update'))->count(),
            'deletes' => queriesStartingWith($queries, 'delete from budget_transactions'),
            'upserts' => queriesStartingWith($queries, 'insert into budget_transactions'),
        ];
    };

    // All three ran once per transaction before (PHP-LARAVEL-83 upstream). One
    // delete for the transactions matching nothing, one for those matching $period.
    expect($countFor(4))->toBe(['locks' => 1, 'deletes' => 2, 'upserts' => 1])
        ->and($countFor(16))->toBe(['locks' => 1, 'deletes' => 2, 'upserts' => 1]);
});

test('reassigning a batch drops stale snapshots, keeps current ones and refreshes their amounts', function () {
    $tracked = Category::factory()->create(['user_id' => $this->user->id]);
    $other = Category::factory()->create(['user_id' => $this->user->id]);
    $period = periodTracking($tracked);
    $stalePeriod = periodTracking($other);

    $make = fn (?Category $category, int $amount): Transaction => Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category?->id,
        'transaction_date' => now()->subDays(2),
        'amount' => $amount,
    ]);

    $moved = $make($tracked, -1000);
    $changed = $make($tracked, -2500);
    $unchanged = $make($tracked, -3000);
    $orphaned = $make(null, -4000);
    // Creating them assigned them already; start from the rows below.
    BudgetTransaction::query()->delete();

    // Moved from $other to $tracked: the stale row goes, a new one comes.
    BudgetTransaction::factory()->create(['transaction_id' => $moved->id, 'budget_period_id' => $stalePeriod->id, 'amount' => 1000]);

    // Still tracked, amount changed since its snapshot.
    BudgetTransaction::factory()->create(['transaction_id' => $changed->id, 'budget_period_id' => $period->id, 'amount' => 2000]);

    // Still tracked, snapshot already right: left untouched.
    $untouched = BudgetTransaction::factory()->create([
        'transaction_id' => $unchanged->id,
        'budget_period_id' => $period->id,
        'amount' => 3000,
        'updated_at' => now()->subDay(),
    ]);

    // No longer tracked by anything: every row goes.
    BudgetTransaction::factory()->create(['transaction_id' => $orphaned->id, 'budget_period_id' => $period->id]);
    BudgetTransaction::factory()->create(['transaction_id' => $orphaned->id, 'budget_period_id' => $stalePeriod->id]);

    $this->service->assignTransactions([$moved, $changed, $unchanged, $orphaned], notify: false);

    $amountIn = fn (Transaction $transaction): int => (int) BudgetTransaction::query()
        ->where('transaction_id', $transaction->id)
        ->value('amount');

    expect(periodIdsOf($moved))->toBe([$period->id])
        ->and($amountIn($moved))->toBe(1000)
        ->and(periodIdsOf($changed))->toBe([$period->id])
        ->and($amountIn($changed))->toBe(2500)
        ->and(periodIdsOf($unchanged))->toBe([$period->id])
        ->and($untouched->fresh()->updated_at->equalTo($untouched->updated_at))->toBeTrue()
        ->and(periodIdsOf($orphaned))->toBe([]);
});

/**
 * Bind a notification service that records what it is told instead of sending.
 */
function recordingNotifications(): BudgetNotificationService
{
    $notifications = new class extends BudgetNotificationService
    {
        /** @var array<string, array{matching: array<int, string>, created: array<int, string>}> */
        public array $calls = [];

        public function handleAssignment(Transaction $transaction, array $matchingPeriodIds, array $createdPeriodIds): void
        {
            $this->calls[$transaction->id] = ['matching' => $matchingPeriodIds, 'created' => $createdPeriodIds];
        }
    };

    app()->instance(BudgetNotificationService::class, $notifications);

    return $notifications;
}

test('reassigning a batch tells the notifications which periods each transaction newly joined', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);
    $period = periodTracking($category);
    $secondPeriod = periodTracking($category);

    $make = fn (): Transaction => Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(2),
    ]);

    $fresh = $make();
    $halfAssigned = $make();
    // Creating them assigned them already; start from the row below.
    BudgetTransaction::query()->delete();
    BudgetTransaction::factory()->create(['transaction_id' => $halfAssigned->id, 'budget_period_id' => $period->id]);
    $unowned = $make();
    $unowned->forceFill(['user_id' => null]);

    $notifications = recordingNotifications();

    app(BudgetTransactionService::class)->assignTransactions([$fresh, $halfAssigned, $unowned]);

    $both = [$period->id, $secondPeriod->id];

    expect($notifications->calls)->toHaveKeys([$fresh->id, $halfAssigned->id])->toHaveCount(2)
        ->and($notifications->calls[$fresh->id]['matching'])->toEqualCanonicalizing($both)
        ->and($notifications->calls[$fresh->id]['created'])->toEqualCanonicalizing($both)
        ->and($notifications->calls[$halfAssigned->id]['matching'])->toEqualCanonicalizing($both)
        ->and($notifications->calls[$halfAssigned->id]['created'])->toBe([$secondPeriod->id]);
});

test('reassigning a batch without notifying sends nothing', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);
    periodTracking($category);
    $transaction = Transaction::factory()->forUser($this->user)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(2),
    ]);

    $notifications = recordingNotifications();

    app(BudgetTransactionService::class)->assignTransactions([$transaction], notify: false);

    expect($notifications->calls)->toBe([])
        ->and(periodIdsOf($transaction))->toHaveCount(1);
});

test('reassigning a batch writes it in one deadlock-retried database transaction', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);
    $period = periodTracking($category);
    $transactions = Transaction::factory()->forUser($this->user)->count(3)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(2),
    ]);
    BudgetTransaction::query()->delete();

    $databaseManager = DB::getFacadeRoot();

    DB::shouldReceive('transaction')
        ->once()
        ->withArgs(fn ($callback, $attempts) => $callback instanceof Closure && $attempts === 5)
        ->andReturnUsing(fn ($callback, $attempts) => $databaseManager->transaction($callback, $attempts));

    $this->service->assignTransactions($transactions, notify: false);

    expect($period->budgetTransactions()->count())->toBe(3);
});

test('a notification failing for one transaction of a batch still lets the others go out', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id]);
    periodTracking($category);
    [$failing, $other] = Transaction::factory()->forUser($this->user)->count(2)->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'transaction_date' => now()->subDays(2),
    ])->all();
    BudgetTransaction::query()->delete();

    $notifications = new class($failing->id) extends BudgetNotificationService
    {
        /** @var array<int, string> */
        public array $notified = [];

        public function __construct(private readonly string $failingId) {}

        public function handleAssignment(Transaction $transaction, array $matchingPeriodIds, array $createdPeriodIds): void
        {
            if ($transaction->id === $this->failingId) {
                throw new RuntimeException('Mail server down');
            }

            $this->notified[] = $transaction->id;
        }
    };
    app()->instance(BudgetNotificationService::class, $notifications);
    Exceptions::fake();

    app(BudgetTransactionService::class)->assignTransactions([$failing, $other]);

    expect($notifications->notified)->toBe([$other->id])
        ->and(periodIdsOf($failing))->toHaveCount(1)
        ->and(periodIdsOf($other))->toHaveCount(1);
    Exceptions::assertReported(RuntimeException::class);
});
