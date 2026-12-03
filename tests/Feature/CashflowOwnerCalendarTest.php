<?php

use App\Enums\CategoryType;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

/*
 * The server clock is UTC. Midnight of 1 December 2026 in Auckland (UTC+13) is
 * still 30 November at the server, and one second before midnight in Los
 * Angeles (UTC-8) is already 1 December there: the period the cashflow page
 * opens on, and the one it compares with, are the owner's.
 */

beforeEach(function () {
    Http::fake();
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * An onboarded owner in $timezone with an expense category and an account.
 *
 * @return array{0: User, 1: Category, 2: Account}
 */
function cashflowOwnerIn(string $timezone): array
{
    $owner = User::factory()->onboarded()->create(['timezone' => $timezone]);

    return [
        $owner,
        Category::factory()->create(['user_id' => $owner->id, 'type' => CategoryType::Expense]),
        Account::factory()->create(['user_id' => $owner->id]),
    ];
}

function cashflowOwnerSpend(User $owner, Account $account, Category $category, int $amount, string $date): void
{
    Transaction::factory()->create([
        'user_id' => $owner->id,
        'account_id' => $account->id,
        'category_id' => $category->id,
        'amount' => -$amount,
        'transaction_date' => $date,
    ]);
}

test('the page opens on the owner\'s today, not the server\'s', function (string $timezone, string $serverNow, string $ownerToday) {
    Carbon::setTestNow(Carbon::parse($serverNow, 'UTC'));
    [$owner] = cashflowOwnerIn($timezone);

    $this->actingAs($owner)
        ->get(route('cashflow'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('period', null)
            ->where('periodType', 'month')
            ->where('today', $ownerToday));
})->with([
    'east of UTC, at the owner\'s midnight' => ['Pacific/Auckland', '2026-11-30 11:00:00', '2026-12-01'],
    'west of UTC, at the owner\'s midnight' => ['America/Los_Angeles', '2026-12-01 08:00:00', '2026-12-01'],
    'west of UTC, a second before the owner\'s midnight' => ['America/Los_Angeles', '2026-12-01 07:59:59', '2026-11-30'],
]);

test('the owner\'s month is compared with the month before it, whatever the server\'s date', function (string $timezone, string $serverNow) {
    Carbon::setTestNow(Carbon::parse($serverNow, 'UTC'));
    [$owner, $category, $account] = cashflowOwnerIn($timezone);
    cashflowOwnerSpend($owner, $account, $category, 1000, '2026-12-01');
    cashflowOwnerSpend($owner, $account, $category, 700, '2026-11-30');
    cashflowOwnerSpend($owner, $account, $category, 300, '2026-11-01');
    cashflowOwnerSpend($owner, $account, $category, 9999, '2026-10-31');

    $this->actingAs($owner)
        ->getJson('/api/cashflow/category?'.http_build_query([
            'from' => '2026-12-01', 'to' => '2026-12-31', 'category_id' => $category->id,
        ]))
        ->assertOk()
        ->assertJson([
            'amount' => 1000,
            'previous_amount' => 1000,
            'transactions_count' => 1,
            'previous_period' => ['from' => '2026-11-01', 'to' => '2026-11-30'],
        ]);

    $this->actingAs($owner)
        ->getJson('/api/cashflow/breakdown?'.http_build_query([
            'from' => '2026-12-01', 'to' => '2026-12-31', 'type' => 'expense', 'compare' => 1,
        ]))
        ->assertOk()
        ->assertJsonPath('previous_period', ['from' => '2026-11-01', 'to' => '2026-11-30'])
        ->assertJsonPath('total', 1000)
        ->assertJsonPath('previous_total', 1000);
})->with([
    'east of UTC, at the owner\'s midnight' => ['Pacific/Auckland', '2026-11-30 11:00:00'],
    'west of UTC, at the owner\'s midnight' => ['America/Los_Angeles', '2026-12-01 08:00:00'],
]);

test('another user\'s category and rows cannot be read through the isolated figures', function () {
    [$owner, $category, $account] = cashflowOwnerIn('Europe/Madrid');
    [$stranger, $strangersCategory, $strangersAccount] = cashflowOwnerIn('Europe/Madrid');
    cashflowOwnerSpend($stranger, $strangersAccount, $strangersCategory, 4321, '2026-10-10');
    // A row of the stranger's carrying the owner's category id still is not the owner's.
    cashflowOwnerSpend($stranger, $strangersAccount, $category, 8765, '2026-10-11');
    cashflowOwnerSpend($owner, $account, $category, 1000, '2026-10-12');
    $range = ['from' => '2026-10-01', 'to' => '2026-10-31'];

    $this->actingAs($owner)
        ->getJson('/api/cashflow/category?'.http_build_query([...$range, 'category_id' => $strangersCategory->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('category_id')
        ->assertJsonMissingPath('amount')
        ->assertJsonMissingPath('name');

    $this->actingAs($owner)
        ->getJson('/api/cashflow/category?'.http_build_query([...$range, 'category_id' => $category->id]))
        ->assertOk()
        ->assertJson(['amount' => 1000, 'previous_amount' => 0, 'transactions_count' => 1]);

    $this->actingAs($owner)
        ->getJson('/api/cashflow/trend?'.http_build_query([...$range, 'category_id' => $strangersCategory->id]))
        ->assertOk()
        ->assertJsonPath('data.0.expense', 0)
        ->assertJsonPath('data.0.income', 0);

    $this->actingAs($owner)
        ->getJson('/api/cashflow/sankey?'.http_build_query([...$range, 'category_id' => $strangersCategory->id]))
        ->assertOk()
        ->assertJsonPath('total_expense', 0)
        ->assertJsonPath('total_income', 0)
        ->assertJsonCount(0, 'expense_categories');
});
