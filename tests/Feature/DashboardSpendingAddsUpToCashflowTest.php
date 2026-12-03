<?php

use App\Enums\CategoryType;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionSplitter;
use Carbon\Carbon;

/*
 * The dashboard's "spending this month" card and its cashflow card read the
 * same rows (CashflowAggregateQuery): the categories plus what has no category
 * add up to the cashflow expense for the owner's month. A part of a split is a
 * row of its own, a transfer is on neither side, and what an archived account
 * no longer contributes counts on neither card. The server clock is UTC; the
 * month is the owner's.
 */

beforeEach(function () {
    $this->withoutVite();
    fakeCurrencyApi();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('adds the spending card up to the cashflow expense of the owner\'s month', function (string $timezone, string $now, string $today) {
    Carbon::setTestNow(Carbon::parse($now));
    $user = User::factory()->onboarded()->create(['timezone' => $timezone, 'currency_code' => 'EUR']);
    $account = Account::factory()->create(['user_id' => $user->id, 'currency_code' => 'EUR']);
    $archived = Account::factory()->create(['user_id' => $user->id, 'currency_code' => 'EUR', 'archived_at' => Carbon::parse($today)->startOfMonth()]);
    $category = fn (CategoryType $type): Category => Category::factory()->create(['user_id' => $user->id, 'type' => $type]);
    $food = $category(CategoryType::Expense);
    $home = $category(CategoryType::Expense);
    $transfer = $category(CategoryType::Transfer);
    $row = fn (Account $on, ?Category $in, int $amount, string $date): Transaction => Transaction::factory()->create([
        'user_id' => $user->id,
        'account_id' => $on->id,
        'category_id' => $in?->id,
        'amount' => $amount,
        'currency_code' => $on->currency_code,
        'transaction_date' => $date,
    ]);
    $monthStart = Carbon::parse($today)->startOfMonth()->toDateString();

    $row($account, $home, -20000, $monthStart);
    $row($account, null, -1500, $today);
    $row($account, $transfer, -70000, $today);
    $row($archived, $food, -9000, $today);
    $row($account, $food, -99999, Carbon::parse($monthStart)->subDay()->toDateString());
    app(TransactionSplitter::class)->split($row($account, $food, -10000, $today), [
        ['amount' => -6000, 'category_id' => $food->id],
        ['amount' => -2500, 'category_id' => null],
        ['amount' => -1500, 'category_id' => $transfer->id],
    ]);

    $props = $this->actingAs($user)->get(route('dashboard'), [
        'X-Inertia' => 'true',
        'X-Inertia-Partial-Component' => 'dashboard',
        'X-Inertia-Partial-Data' => 'topCategories,cashflowSummary',
    ])->assertOk()->json('props');
    $spending = $props['topCategories'];
    $expense = $props['cashflowSummary']['current']['expense'];
    $byCategory = collect($spending['categories'])->mapWithKeys(fn (array $item): array => [$item['category_id'] => $item['amount']])->all();

    expect($expense)->toBe(30000)
        ->and($spending['total'])->toBe($expense)
        ->and($byCategory)->toBe([$home->id => 20000, $food->id => 6000])
        ->and($spending['uncategorized'])->toBe(['amount' => 4000, 'count' => 2])
        ->and(array_sum($byCategory) + $spending['uncategorized']['amount'])->toBe($expense)
        ->and($spending['period']['through'])->toBe($today);
})->with([
    'Tokyo at 16:00 UTC on 31 October' => ['Asia/Tokyo', '2026-10-31 16:00:00', '2026-11-01'],
    'Los Angeles at 00:30 UTC on 1 November' => ['America/Los_Angeles', '2026-11-01 00:30:00', '2026-10-31'],
]);
