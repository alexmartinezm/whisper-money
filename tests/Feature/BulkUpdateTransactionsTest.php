<?php

use App\Enums\CategorySource;
use App\Enums\CategoryType;
use App\Jobs\ReassignTransactionsToBudgets;
use App\Models\Account;
use App\Models\AutomationRule;
use App\Models\Category;
use App\Models\Label;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AutomationRuleService;
use Illuminate\Support\Facades\Bus;

beforeEach(function () {
    $this->user = User::factory()->create([
        'email_verified_at' => now(),
        'onboarded_at' => now(),
    ]);
    $this->account = Account::factory()->create(['user_id' => $this->user->id]);
    $this->category = Category::factory()->create(['user_id' => $this->user->id]);
});

it('rejects a filter date that is not a plain Y-m-d date', function () {
    $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'filters' => ['date_from' => '275752-07-04'],
        'category_id' => $this->category->id,
    ])->assertJsonValidationErrors('filters.date_from');
});

it('can bulk update transactions by IDs', function () {
    $transactions = Transaction::factory()
        ->count(3)
        ->create([
            'user_id' => $this->user->id,
            'account_id' => $this->account->id,
            'category_id' => null,
        ]);

    $newCategory = Category::factory()->create(['user_id' => $this->user->id]);

    $response = $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => $transactions->pluck('id')->toArray(),
        'category_id' => $newCategory->id,
    ]);

    $response->assertSuccessful();
    $response->assertJson([
        'message' => 'Transactions updated successfully',
        'count' => 3,
    ]);

    foreach ($transactions as $transaction) {
        expect($transaction->fresh()->category_id)->toBe($newCategory->id);
    }
});

it('returns cleared AI provenance after manual bulk categorization', function () {
    $aiCategory = Category::factory()->create(['user_id' => $this->user->id]);
    $manualCategory = Category::factory()->create(['user_id' => $this->user->id]);
    $transaction = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => $aiCategory->id,
        'category_source' => CategorySource::Ai,
        'ai_confidence' => 0.95,
    ]);

    $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => [$transaction->id],
        'category_id' => $manualCategory->id,
    ])->assertSuccessful()
        ->assertJsonPath('transactions.0.category_source', CategorySource::Manual->value)
        ->assertJsonPath('transactions.0.ai_confidence', null)
        ->assertJsonPath('transactions.0.ai_categorized', false);
});

it('can bulk update transactions by filters with date range', function () {
    Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'transaction_date' => '2024-01-15',
        'category_id' => null,
    ]);

    Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'transaction_date' => '2024-01-20',
        'category_id' => null,
    ]);

    Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'transaction_date' => '2024-02-01',
        'category_id' => null,
    ]);

    $newCategory = Category::factory()->create(['user_id' => $this->user->id]);

    $response = $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'filters' => [
            'date_from' => '2024-01-01',
            'date_to' => '2024-01-31',
        ],
        'category_id' => $newCategory->id,
    ]);

    $response->assertSuccessful();
    $response->assertJson([
        'message' => 'Transactions updated successfully',
        'count' => 2,
    ]);

    $januaryTransactions = Transaction::query()
        ->where('user_id', $this->user->id)
        ->whereDate('transaction_date', '>=', '2024-01-01')
        ->whereDate('transaction_date', '<=', '2024-01-31')
        ->get();

    foreach ($januaryTransactions as $transaction) {
        expect($transaction->category_id)->toBe($newCategory->id);
    }

    $februaryTransaction = Transaction::query()
        ->where('user_id', $this->user->id)
        ->whereDate('transaction_date', '2024-02-01')
        ->first();

    expect($februaryTransaction->category_id)->toBeNull();
});

it('can bulk update transactions by filters with amount range', function () {
    Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'amount' => '5000',
        'category_id' => null,
    ]);

    Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'amount' => '15000',
        'category_id' => null,
    ]);

    Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'amount' => '25000',
        'category_id' => null,
    ]);

    $newCategory = Category::factory()->create(['user_id' => $this->user->id]);

    $response = $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'filters' => [
            'amount_min' => 100,
            'amount_max' => 200,
        ],
        'category_id' => $newCategory->id,
    ]);

    $response->assertSuccessful();

    $midRangeTransaction = Transaction::query()
        ->where('user_id', $this->user->id)
        ->where('amount', '15000')
        ->first();

    expect($midRangeTransaction->category_id)->toBe($newCategory->id);

    $lowTransaction = Transaction::query()
        ->where('user_id', $this->user->id)
        ->where('amount', '5000')
        ->first();

    expect($lowTransaction->category_id)->toBeNull();

    $highTransaction = Transaction::query()
        ->where('user_id', $this->user->id)
        ->where('amount', '25000')
        ->first();

    expect($highTransaction->category_id)->toBeNull();
});

it('can bulk update transactions by filters with category filter', function () {
    $categoryA = Category::factory()->create(['user_id' => $this->user->id]);
    $categoryB = Category::factory()->create(['user_id' => $this->user->id]);
    $categoryC = Category::factory()->create(['user_id' => $this->user->id]);

    Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => $categoryA->id,
    ]);

    Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => $categoryA->id,
    ]);

    Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => $categoryB->id,
    ]);

    $response = $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'filters' => [
            'category_ids' => [$categoryA->id],
        ],
        'category_id' => $categoryC->id,
    ]);

    $response->assertSuccessful();
    $response->assertJson([
        'count' => 2,
    ]);

    $updatedTransactions = Transaction::query()
        ->where('user_id', $this->user->id)
        ->where('category_id', $categoryC->id)
        ->count();

    expect($updatedTransactions)->toBe(2);

    $unchangedTransaction = Transaction::query()
        ->where('user_id', $this->user->id)
        ->where('category_id', $categoryB->id)
        ->count();

    expect($unchangedTransaction)->toBe(1);
});

it('can bulk update transactions with labels by IDs', function () {
    $transactions = Transaction::factory()
        ->count(2)
        ->create([
            'user_id' => $this->user->id,
            'account_id' => $this->account->id,
        ]);

    $label1 = Label::factory()->create(['user_id' => $this->user->id]);
    $label2 = Label::factory()->create(['user_id' => $this->user->id]);

    $response = $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => $transactions->pluck('id')->toArray(),
        'label_ids' => [$label1->id, $label2->id],
    ]);

    $response->assertSuccessful();

    foreach ($transactions as $transaction) {
        $labelIds = $transaction->fresh()->labels->pluck('id')->toArray();
        expect($labelIds)->toContain($label1->id);
        expect($labelIds)->toContain($label2->id);
    }
});

it('bulk update adds labels and keeps the ones a row already has', function () {
    $label1 = Label::factory()->create(['user_id' => $this->user->id, 'name' => 'Old Label 1']);
    $label2 = Label::factory()->create(['user_id' => $this->user->id, 'name' => 'Old Label 2']);
    $label3 = Label::factory()->create(['user_id' => $this->user->id, 'name' => 'New Label']);

    $transactions = Transaction::factory()
        ->count(2)
        ->create([
            'user_id' => $this->user->id,
            'account_id' => $this->account->id,
        ]);

    foreach ($transactions as $transaction) {
        $transaction->labels()->attach([$label1->id, $label2->id]);
    }

    $response = $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => $transactions->pluck('id')->toArray(),
        'label_ids' => [$label3->id],
    ]);

    $response->assertSuccessful();

    foreach ($transactions as $transaction) {
        expect($transaction->fresh()->labels->pluck('id')->all())
            ->toEqualCanonicalizing([$label1->id, $label2->id, $label3->id]);
    }

    expect(collect($response->json('transactions'))->map(fn (array $row): int => count($row['labels']))->all())->toBe([3, 3]);
});

it('adds labels to the rows matching the filters and keeps theirs', function () {
    $existing = Label::factory()->create(['user_id' => $this->user->id]);
    $added = Label::factory()->create(['user_id' => $this->user->id]);
    $matching = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => $this->category->id,
    ]);
    $matching->labels()->attach($existing->id);
    $outside = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => Category::factory()->create(['user_id' => $this->user->id])->id,
    ]);
    $outside->labels()->attach($existing->id);

    $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'filters' => ['category_ids' => [$this->category->id]],
        'label_ids' => [$added->id],
    ])->assertSuccessful();

    expect($matching->fresh()->labels->pluck('id')->all())->toEqualCanonicalizing([$existing->id, $added->id])
        ->and($outside->fresh()->labels->pluck('id')->all())->toBe([$existing->id]);
});

it('can never clear labels through an add', function (?array $labelIds) {
    $label = Label::factory()->create(['user_id' => $this->user->id]);
    $transaction = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
    ]);
    $transaction->labels()->attach($label->id);

    $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => [$transaction->id],
        'label_ids' => $labelIds,
    ])->assertBadRequest();

    expect($transaction->fresh()->labels->pluck('id')->all())->toBe([$label->id]);
})->with([
    'an empty list' => [[]],
    'null' => [null],
]);

it('reports only the rows an add actually changed', function () {
    Bus::fake([ReassignTransactionsToBudgets::class]);

    $label = Label::factory()->create(['user_id' => $this->user->id]);
    $alreadyLabelled = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
    ]);
    $alreadyLabelled->labels()->attach($label->id);
    $unlabelled = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
    ]);

    $response = $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => [$alreadyLabelled->id, $unlabelled->id],
        'label_ids' => [$label->id],
    ])->assertSuccessful();

    expect($response->json('updated_ids'))->toBe([$unlabelled->id])
        ->and($response->json('count'))->toBe(2);

    Bus::assertDispatched(
        ReassignTransactionsToBudgets::class,
        fn (ReassignTransactionsToBudgets $job): bool => $job->transactionIds === [$unlabelled->id] && $job->notify === false,
    );
});

it('adds a label to a split part, keeping its labels, its amount and its sibling', function () {
    $existing = Label::factory()->create(['user_id' => $this->user->id]);
    $added = Label::factory()->create(['user_id' => $this->user->id]);
    $original = Transaction::factory()->plaintext()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => null,
        'amount' => -10000,
    ]);
    [$part, $sibling] = splitIntoParts($original, [
        ['amount' => -7000, 'category_id' => $this->category->id, 'label_ids' => [$existing->id]],
        ['amount' => -3000, 'category_id' => $this->category->id, 'label_ids' => [$existing->id]],
    ])->all();

    $response = $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => [$part->id],
        'label_ids' => [$added->id],
    ])->assertSuccessful();

    expect($response->json('updated_ids'))->toBe([$part->id])
        ->and($part->fresh()->labels->pluck('id')->all())->toEqualCanonicalizing([$existing->id, $added->id])
        ->and($part->fresh()->amount)->toBe(-7000)
        ->and($part->fresh()->split_parent_id)->toBe($original->id)
        ->and($sibling->fresh()->labels->pluck('id')->all())->toBe([$existing->id]);
});

it('adds a label to an encrypted row without touching what is encrypted', function () {
    $existing = Label::factory()->create(['user_id' => $this->user->id]);
    $added = Label::factory()->create(['user_id' => $this->user->id]);
    $encrypted = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
    ]);
    $encrypted->labels()->attach($existing->id);

    expect($encrypted->description_iv)->not->toBeNull();

    $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => [$encrypted->id],
        'label_ids' => [$added->id],
    ])->assertSuccessful();

    $fresh = $encrypted->fresh();

    expect($fresh->labels->pluck('id')->all())->toEqualCanonicalizing([$existing->id, $added->id])
        ->and($fresh->description)->toBe($encrypted->description)
        ->and($fresh->description_iv)->toBe($encrypted->description_iv);
});

it('keeps a label a rule set when another is added, and the added one when rules run again', function () {
    $ruleLabel = Label::factory()->create(['user_id' => $this->user->id]);
    $added = Label::factory()->create(['user_id' => $this->user->id]);
    $rule = AutomationRule::factory()->create([
        'user_id' => $this->user->id,
        'rules_json' => ['in' => ['coffee', ['var' => 'description']]],
        'action_category_id' => $this->category->id,
    ]);
    $rule->labels()->sync([$ruleLabel->id]);
    $transaction = Transaction::factory()->plaintext()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => null,
        'description' => 'Coffee shop',
    ]);
    $service = app(AutomationRuleService::class);
    $service->applyRules($transaction);

    expect($transaction->fresh()->labels->pluck('id')->all())->toBe([$ruleLabel->id]);

    $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => [$transaction->id],
        'label_ids' => [$added->id],
    ])->assertSuccessful();

    $service->applyRules($transaction->fresh());

    expect($transaction->fresh()->labels->pluck('id')->all())->toEqualCanonicalizing([$ruleLabel->id, $added->id]);
});

it('returns the emptied rows when the bulk action removes every label', function () {
    // The client rebuilds `label_ids` from the `labels` of the rows this
    // response carries, and the table renders the badges from `label_ids`. A
    // removal that left the row out of `transactions`, or returned it with its
    // old labels, would detach them server-side and leave the badges on screen.
    $label = Label::factory()->create(['user_id' => $this->user->id, 'name' => 'Work']);

    $transaction = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
    ]);
    $transaction->labels()->attach([$label->id]);

    $response = $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => [$transaction->id],
        'remove_all_labels' => true,
    ])->assertSuccessful();

    expect($response->json('updated_ids'))->toContain($transaction->id);

    $returned = collect($response->json('transactions'))->firstWhere('id', $transaction->id);

    expect($returned)->not->toBeNull()
        ->and($returned['labels'])->toBe([])
        ->and($transaction->fresh()->labels)->toHaveCount(0);
});

it('removes every label from the rows matching the filters and no others', function () {
    $label = Label::factory()->create(['user_id' => $this->user->id]);
    $matching = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => $this->category->id,
    ]);
    $matching->labels()->attach($label->id);
    $outside = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => Category::factory()->create(['user_id' => $this->user->id])->id,
    ]);
    $outside->labels()->attach($label->id);

    $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'filters' => ['category_ids' => [$this->category->id]],
        'remove_all_labels' => true,
    ])->assertSuccessful();

    expect($matching->fresh()->labels)->toHaveCount(0)
        ->and($outside->fresh()->labels)->toHaveCount(1);
});

it('refuses a write that names no rows', function (array $write) {
    $label = Label::factory()->create(['user_id' => $this->user->id]);
    $transactions = Transaction::factory()->count(2)->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => $this->category->id,
        'notes' => 'bm90ZS1jaXBoZXI=',
        'notes_iv' => 'abcdefghijklmnop',
    ]);
    $transactions->each(fn (Transaction $transaction) => $transaction->labels()->attach($label->id));

    $this->actingAs($this->user)
        ->patchJson('/transactions/bulk', $write)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('transaction_ids');

    foreach ($transactions as $transaction) {
        $fresh = $transaction->fresh();

        expect($fresh->labels->pluck('id')->all())->toBe([$label->id])
            ->and($fresh->category_id)->toBe($this->category->id)
            ->and($fresh->notes)->toBe('bm90ZS1jaXBoZXI=')
            ->and($fresh->notes_iv)->toBe('abcdefghijklmnop');
    }
})->with([
    'removing every label' => [['remove_all_labels' => true]],
    'clearing the category' => [['category_id' => null]],
    'clearing the notes' => [['notes' => null]],
    'clearing the notes iv' => [['notes_iv' => null]],
    'setting a category' => fn (): array => ['category_id' => Category::factory()->create(['user_id' => $this->user->id])->id],
    'setting notes' => [['notes' => 'Replaced']],
    'setting a notes iv' => [['notes_iv' => 'ponmlkjihgfedcba']],
    'adding a label' => fn (): array => ['label_ids' => [Label::factory()->create(['user_id' => $this->user->id])->id]],
]);

it('still answers an empty request with nothing to update', function () {
    $this->actingAs($this->user)
        ->patchJson('/transactions/bulk', [])
        ->assertBadRequest()
        ->assertJsonPath('message', 'No update data provided.');
});

it('refuses a target that is null or empty, for a removal too', function (array $target) {
    $label = Label::factory()->create(['user_id' => $this->user->id]);
    $transaction = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
    ]);
    $transaction->labels()->attach($label->id);

    $this->actingAs($this->user)
        ->patchJson('/transactions/bulk', ['remove_all_labels' => true, ...$target])
        ->assertUnprocessable();

    expect($transaction->fresh()->labels)->toHaveCount(1);
})->with([
    'null filters' => [['filters' => null]],
    'null ids' => [['transaction_ids' => null]],
    'no ids' => [['transaction_ids' => []]],
]);

it('takes a select-all with no filter set as naming every row', function () {
    $label = Label::factory()->create(['user_id' => $this->user->id]);
    $transactions = Transaction::factory()->count(2)->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
    ]);
    $transactions->each(fn (Transaction $transaction) => $transaction->labels()->attach($label->id));

    // The body the client sends: an empty object, not a missing key.
    $this->actingAs($this->user)->call(
        'PATCH',
        '/transactions/bulk',
        server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        content: '{"filters":{},"remove_all_labels":true}',
    )->assertSuccessful();

    foreach ($transactions as $transaction) {
        expect($transaction->fresh()->labels)->toHaveCount(0);
    }
});

it('refuses a remove-all that also names labels, or that is not a plain yes', function (array $request) {
    $label = Label::factory()->create(['user_id' => $this->user->id]);
    $transaction = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
    ]);
    $transaction->labels()->attach($label->id);

    $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => [$transaction->id],
        ...$request,
        'label_ids' => $request['label_ids'] ?? null,
    ])->assertUnprocessable();

    expect($transaction->fresh()->labels->pluck('id')->all())->toBe([$label->id]);
})->with([
    'with labels' => fn (): array => [
        'remove_all_labels' => true,
        'label_ids' => [Label::factory()->create(['user_id' => $this->user->id])->id],
    ],
    'false' => [['remove_all_labels' => false]],
]);

it('bulk updates only the rows of a category type, split parts each on their own category', function () {
    $groceries = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
    $piggyBank = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Savings]);
    $target = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
    $inType = fn (Category $category): Transaction => Transaction::factory()->plaintext()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => $category->id,
    ]);

    $matching = $inType($groceries);
    $outside = $inType($piggyBank);
    $uncategorized = Transaction::factory()->plaintext()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => null,
    ]);
    [$groceriesPart, $savingsPart] = splitIntoParts(Transaction::factory()->plaintext()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => null,
        'amount' => -10000,
    ]), [
        ['amount' => -7000, 'category_id' => $groceries->id],
        ['amount' => -3000, 'category_id' => $piggyBank->id],
    ])->all();

    $response = $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'filters' => ['category_types' => ['expense']],
        'category_id' => $target->id,
    ])->assertSuccessful();

    expect($response->json('updated_ids'))->toEqualCanonicalizing([$matching->id, $groceriesPart->id])
        ->and($matching->fresh()->category_id)->toBe($target->id)
        ->and($groceriesPart->fresh()->category_id)->toBe($target->id)
        ->and($outside->fresh()->category_id)->toBe($piggyBank->id)
        ->and($savingsPart->fresh()->category_id)->toBe($piggyBank->id)
        ->and($uncategorized->fresh()->category_id)->toBeNull();
});

/**
 * One row of each kind the "Uncategorized" filter has to tell apart: the row it
 * lists, one with a category, the two parts of a split (one left without a
 * category, which it lists, and one with a category), and a stranger's.
 *
 * @return array{uncategorized: Transaction, categorized: Transaction, uncategorized_part: Transaction, categorized_part: Transaction, foreign: Transaction}
 */
function uncategorizedFilterRows(User $user, Account $account, Category $category): array
{
    $rowIn = fn (?string $categoryId): Transaction => Transaction::factory()->plaintext()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $categoryId,
    ]);
    $original = $rowIn(null);
    $original->update(['amount' => -5000]);
    [$uncategorizedPart, $categorizedPart] = splitIntoParts($original, [
        ['amount' => -2000, 'category_id' => null],
        ['amount' => -3000, 'category_id' => $category->id],
    ])->all();

    $stranger = User::factory()->create();

    return [
        'uncategorized' => $rowIn(null),
        'categorized' => $rowIn($category->id),
        'uncategorized_part' => $uncategorizedPart,
        'categorized_part' => $categorizedPart,
        'foreign' => Transaction::factory()->plaintext()->create([
            'user_id' => $stranger->id,
            'account_id' => Account::factory()->create(['user_id' => $stranger->id])->id,
            'category_id' => null,
        ]),
    ];
}

it('categorizes the rows the Uncategorized filter lists and no others', function () {
    $rows = uncategorizedFilterRows($this->user, $this->account, $this->category);
    $target = Category::factory()->create(['user_id' => $this->user->id]);

    // What the list says it holds under this filter: the uncategorized row and part.
    $this->actingAs($this->user)
        ->getJson('/api/transactions/listed-count?category_ids=uncategorized')
        ->assertOk()
        ->assertJsonPath('count', 2);

    $response = $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'filters' => ['category_ids' => ['uncategorized']],
        'category_id' => $target->id,
    ])->assertSuccessful();

    expect($response->json('updated_ids'))->toEqualCanonicalizing([$rows['uncategorized']->id, $rows['uncategorized_part']->id])
        ->and($rows['uncategorized']->fresh()->category_id)->toBe($target->id)
        ->and($rows['uncategorized_part']->fresh()->category_id)->toBe($target->id)
        ->and($rows['categorized']->fresh()->category_id)->toBe($this->category->id)
        ->and($rows['categorized_part']->fresh()->category_id)->toBe($this->category->id)
        ->and($rows['foreign']->fresh()->category_id)->toBeNull();
});

it('labels the rows the Uncategorized filter lists and no others', function () {
    $rows = uncategorizedFilterRows($this->user, $this->account, $this->category);
    $label = Label::factory()->create(['user_id' => $this->user->id]);

    $response = $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'filters' => ['category_ids' => ['uncategorized']],
        'label_ids' => [$label->id],
    ])->assertSuccessful();

    expect($response->json('updated_ids'))->toEqualCanonicalizing([$rows['uncategorized']->id, $rows['uncategorized_part']->id])
        ->and($rows['uncategorized']->fresh()->labels)->toHaveCount(1)
        ->and($rows['uncategorized_part']->fresh()->labels)->toHaveCount(1)
        ->and($rows['categorized']->fresh()->labels)->toHaveCount(0)
        ->and($rows['categorized_part']->fresh()->labels)->toHaveCount(0)
        ->and($rows['foreign']->fresh()->labels)->toHaveCount(0);
});

it('takes Uncategorized alongside a real category, as the list does', function () {
    $rows = uncategorizedFilterRows($this->user, $this->account, $this->category);
    $outside = Transaction::factory()->plaintext()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => Category::factory()->create(['user_id' => $this->user->id])->id,
    ]);
    $label = Label::factory()->create(['user_id' => $this->user->id]);

    $response = $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'filters' => ['category_ids' => ['uncategorized', $this->category->id]],
        'label_ids' => [$label->id],
    ])->assertSuccessful();

    expect($response->json('updated_ids'))->toEqualCanonicalizing([
        $rows['uncategorized']->id,
        $rows['categorized']->id,
        $rows['uncategorized_part']->id,
        $rows['categorized_part']->id,
    ])->and($outside->fresh()->labels)->toHaveCount(0)
        ->and($rows['foreign']->fresh()->labels)->toHaveCount(0);
});

it('refuses any other id in a category filter, whoever it belongs to', function (string $categoryId, string $message) {
    $rows = uncategorizedFilterRows($this->user, $this->account, $this->category);
    $target = Category::factory()->create(['user_id' => $this->user->id]);

    $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'filters' => ['category_ids' => ['uncategorized', $categoryId]],
        'category_id' => $target->id,
    ])->assertJsonValidationErrors(['filters.category_ids.1' => $message])
        ->assertJsonMissingValidationErrors('filters.category_ids.0');

    expect($rows['uncategorized']->fresh()->category_id)->toBeNull();
})->with([
    'not an id' => [fn (): string => 'UNCATEGORIZED', 'must be a valid UUID'],
    'another user\'s category' => [fn (): string => Category::factory()->create()->id, 'do not belong to you'],
    'a uuid of nothing' => [fn (): string => '019a0000-0000-7000-8000-000000000000', 'do not belong to you'],
]);

it('refuses a category type that does not exist in a bulk update', function () {
    $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'filters' => ['category_types' => ['gifts']],
        'category_id' => $this->category->id,
    ])->assertJsonValidationErrors('filters.category_types.0');
});

it('refuses to update all transactions when no filters or IDs are provided', function () {
    $transactions = Transaction::factory()
        ->count(3)
        ->create([
            'user_id' => $this->user->id,
            'account_id' => $this->account->id,
            'category_id' => null,
        ]);

    $newCategory = Category::factory()->create(['user_id' => $this->user->id]);

    $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'category_id' => $newCategory->id,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('transaction_ids');

    foreach ($transactions as $transaction) {
        expect($transaction->fresh()->category_id)->toBeNull();
    }
});

it('validates that at least one update field is provided', function () {
    $transaction = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
    ]);

    $response = $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => [$transaction->id],
    ]);

    $response->assertStatus(400);
    $response->assertJson([
        'message' => 'No update data provided.',
    ]);
});

it('only updates transactions belonging to the authenticated user', function () {
    $otherUser = User::factory()->create([
        'email_verified_at' => now(),
        'onboarded_at' => now(),
    ]);
    $otherAccount = Account::factory()->create(['user_id' => $otherUser->id]);

    $myTransaction = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => null,
    ]);

    $otherTransaction = Transaction::factory()->create([
        'user_id' => $otherUser->id,
        'account_id' => $otherAccount->id,
        'category_id' => null,
    ]);

    $newCategory = Category::factory()->create(['user_id' => $this->user->id]);

    $response = $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => [$myTransaction->id, $otherTransaction->id],
        'category_id' => $newCategory->id,
    ]);

    $response->assertStatus(403);

    expect($myTransaction->fresh()->category_id)->toBeNull();
    expect($otherTransaction->fresh()->category_id)->toBeNull();
});

it('rejects an empty id list rather than falling back to updating everything', function () {
    $transaction = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => null,
    ]);

    $newCategory = Category::factory()->create(['user_id' => $this->user->id]);

    // The controller reads "no transaction_ids" as "use the filters", so an empty
    // array must not reach it as an empty selection.
    $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => [],
        'category_id' => $newCategory->id,
    ])->assertStatus(422);

    expect($transaction->fresh()->category_id)->toBeNull();
});

it('replaces the note of every selected row, whatever note it had', function () {
    $withNote = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'notes' => 'Old note',
    ]);
    $withoutNote = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'notes' => null,
    ]);
    $untouched = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'notes' => 'Keep me',
    ]);

    $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => [$withNote->id, $withoutNote->id],
        'notes' => 'Shared dinner',
    ])->assertSuccessful()->assertJson(['count' => 2]);

    expect($withNote->fresh()->notes)->toBe('Shared dinner')
        ->and($withoutNote->fresh()->notes)->toBe('Shared dinner')
        ->and($untouched->fresh()->notes)->toBe('Keep me');
});

it('removes the note of every selected row when it is sent empty', function () {
    $transactions = Transaction::factory()->count(2)->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'notes' => 'Old note',
    ]);

    $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => $transactions->pluck('id')->all(),
        'notes' => null,
    ])->assertSuccessful();

    foreach ($transactions as $transaction) {
        expect($transaction->fresh()->notes)->toBeNull();
    }
});

it('sets the note of every row matching the filters', function () {
    $january = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'transaction_date' => '2024-01-15',
        'notes' => 'Old note',
    ]);
    $february = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'transaction_date' => '2024-02-15',
        'notes' => null,
    ]);

    $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'filters' => ['date_from' => '2024-01-01', 'date_to' => '2024-01-31'],
        'notes' => 'Trip',
    ])->assertSuccessful()->assertJson(['count' => 1]);

    expect($january->fresh()->notes)->toBe('Trip')
        ->and($february->fresh()->notes)->toBeNull();
});

it('replaces a note still encrypted on the device with a plain one, its IV gone', function () {
    $legacy = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'notes' => 'bm90ZS1jaXBoZXI=',
        'notes_iv' => 'abcdefghijklmnop',
    ]);

    $this->actingAs($this->user)->patchJson('/transactions/bulk', [
        'transaction_ids' => [$legacy->id],
        'notes' => 'Trip',
        'notes_iv' => null,
    ])->assertSuccessful()->assertJsonPath('transactions.0.notes_iv', null);

    expect($legacy->fresh())
        ->notes->toBe('Trip')
        ->notes_iv->toBeNull();
});
