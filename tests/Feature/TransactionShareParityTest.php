<?php

use App\Enums\AccountType;
use App\Enums\CategoryType;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CategorySpendingService;
use App\Support\OwnershipShare;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * One rounding rule for the owner's share, whichever side works it out:
 * Transaction::OWNED_AMOUNT_SQL in MySQL, OwnershipShare in PHP. Both weigh
 * each row by its own share, else its account's, else all of it, and round
 * half away from zero.
 */

beforeEach(function () {
    Http::fake();

    $this->user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
});

test('the SQL owned amount and OwnershipShare agree on every amount and share, ties included', function () {
    $amounts = [1, -1, 101, -101, 5000, -5000, 15000, -15000, -3333, 2004, -2005, 987654321, -123456789012];
    $shares = [0, 0.01, 33.33, 35.71, 50, 99.99, 100, null];
    $halfOwned = Account::factory()->create(['user_id' => $this->user->id, 'type' => AccountType::Checking, 'ownership_percentage' => 50]);

    Transaction::withoutEvents(function () use ($halfOwned, $amounts, $shares): void {
        foreach ($amounts as $amount) {
            foreach ($shares as $share) {
                Transaction::factory()->create([
                    'user_id' => $this->user->id,
                    'account_id' => $halfOwned->id,
                    'amount' => $amount,
                    'ownership_percentage' => $share,
                ]);
            }
        }
    });

    $inSql = Transaction::query()
        ->joinOwningAccount()
        ->select('transactions.id')
        ->selectRaw(Transaction::OWNED_AMOUNT_SQL.' as owned_amount')
        ->toBase()
        ->get()
        ->mapWithKeys(fn (stdClass $row): array => [$row->id => (int) $row->owned_amount])
        ->sortKeys()
        ->all();

    $rows = Transaction::query()->with('account')->get();
    $inPhp = $rows
        ->mapWithKeys(fn (Transaction $row): array => [$row->id => OwnershipShare::of($row->amount, OwnershipShare::effective($row->ownership_percentage, $row->account->ownership_percentage))])
        ->sortKeys()
        ->all();
    $throughTheModel = $rows
        ->mapWithKeys(fn (Transaction $row): array => [$row->id => $row->ownerShareOf($row->amount)])
        ->sortKeys()
        ->all();

    expect($inSql)->toHaveCount(count($amounts) * count($shares))
        ->and($inPhp)->toBe($inSql)
        ->and($throughTheModel)->toBe($inSql);
});

test('both sides round the halves away from zero, and read no share anywhere as all of it', function (int $amount, int|float|null $share, ?int $accountShare, int $expected) {
    $inSql = DB::selectOne(
        'select '.Transaction::OWNED_AMOUNT_SQL.' as owned_amount'
        .' from (select cast(? as signed) as amount, cast(? as decimal(5,2)) as ownership_percentage) as transactions'
        .' cross join (select cast(? as signed) as ownership_percentage) as accounts',
        [$amount, $share, $accountShare],
    );

    expect((int) $inSql->owned_amount)->toBe($expected)
        ->and(OwnershipShare::of($amount, OwnershipShare::effective($share, $accountShare)))->toBe($expected);
})->with([
    'a cent at half' => [1, 50, 100, 1],
    'a negative cent at half' => [-1, 50, 100, -1],
    'a hundredth of a percent at the half' => [5000, 0.01, 100, 1],
    'a negative hundredth of a percent past the half' => [-15000, 0.01, 100, -2],
    'a third at the half' => [5000, 33.33, 100, 1667],
    'a two-decimal share at the half' => [-5000, 35.71, 100, -1786],
    'no share inherits the account\'s' => [-1001, null, 50, -501],
    'no share and no account share is all of it' => [-1001, null, null, -1001],
    'none of it' => [-123456789012, 0, 50, 0],
    'large' => [-123456789012, 99.99, 100, -123444443333],
]);

test('spending by category weighs each row by its own share, not by its account\'s under the same name', function () {
    $groceries = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
    $halfOwned = Account::factory()->create(['user_id' => $this->user->id, 'type' => AccountType::Checking, 'ownership_percentage' => 50]);

    foreach ([25, 100, null, 0] as $share) {
        Transaction::factory()->create([
            'user_id' => $this->user->id,
            'account_id' => $halfOwned->id,
            'category_id' => $groceries->id,
            'amount' => -80000,
            'transaction_date' => now(),
            'ownership_percentage' => $share,
        ]);
    }

    $spending = app(CategorySpendingService::class)->forPeriod($this->user->id, now()->startOfMonth(), now()->endOfMonth());

    expect($spending->firstWhere('category_id', $groceries->id)['amount'])->toBe(20000 + 80000 + 40000 + 0);
});
