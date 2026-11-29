<?php

use App\Http\Resources\V1\TransactionResource;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Http\Request;

it('writes a split part as a plain row that names its original, with no split lines', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id]);
    $category = Category::factory()->create(['user_id' => $user->id, 'name' => 'Food']);
    $original = Transaction::factory()->plaintext()->create(['user_id' => $user->id, 'account_id' => $account->id, 'amount' => -1_000]);
    $part = splitIntoParts($original, [
        ['amount' => -600, 'category_id' => $category->id],
        ['amount' => -400, 'category_id' => null],
    ])->first();

    $row = (new TransactionResource($part))->toArray(new Request);

    expect($row)->not->toHaveKeys(['splits', 'is_split', 'split_count'])
        ->and($row['amount'])->toBe(-600)
        ->and($row['split_parent_id'])->toBe($original->id);
});

it('writes nothing of a field still encrypted on the device', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'name' => 'YWNjb3VudA==', 'name_iv' => 'abcdefghijklmnop']);
    $transaction = Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'description' => 'ZGVzY3JpcHRpb24=',
        'description_iv' => 'abcdefghijklmnop',
        'notes' => 'bm90ZXM=',
        'notes_iv' => 'abcdefghijklmnop',
    ]);

    $row = (new TransactionResource($transaction))->toArray(new Request);

    expect($row['description'])->toBe('')
        ->and($row['notes'])->toBe('')
        ->and($row['account'])->toBe(['id' => $account->id, 'name' => '']);
});

it('keeps a plain field and an empty note as they are', function () {
    $user = User::factory()->create();
    $transaction = Transaction::factory()->plaintext()->create([
        'user_id' => $user->id,
        'account_id' => Account::factory()->create(['user_id' => $user->id, 'name' => 'Main'])->id,
        'description' => 'Market',
        'notes' => null,
    ]);

    $row = (new TransactionResource($transaction))->toArray(new Request);

    expect($row['description'])->toBe('Market')
        ->and($row['notes'])->toBeNull()
        ->and($row['account']['name'])->toBe('Main');
});
