<?php

use App\Enums\AccountType;
use App\Enums\CategoryType;
use App\Models\Account;
use App\Models\Category;
use App\Models\ExchangeRate;
use App\Models\Label;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    $this->user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $this->account = Account::factory()->create(['user_id' => $this->user->id]);
});

function dayTransaction(string $date, int $amount, string $currency = 'EUR', array $attributes = []): Transaction
{
    return Transaction::factory()->create([
        'user_id' => test()->user->id,
        'account_id' => test()->account->id,
        'transaction_date' => $date,
        'amount' => $amount,
        'currency_code' => $currency,
        ...$attributes,
    ]);
}

/**
 * @return array<string, array{count: int, total: ?int}>
 */
function dayTotalsFor(array $query = []): array
{
    $response = actingAs(test()->user)
        ->get(route('transactions.index', $query))
        ->assertSuccessful();

    $dayTotals = $response->viewData('page')['props']['dayTotals'];
    ksort($dayTotals);

    return $dayTotals;
}

test('it counts and adds up every transaction of each day the page shows', function () {
    dayTransaction('2025-11-12', -1500);
    dayTransaction('2025-11-12', 4000);
    dayTransaction('2025-11-11', -250);

    expect(dayTotalsFor())->toBe([
        '2025-11-11' => ['count' => 1, 'total' => -250],
        '2025-11-12' => ['count' => 2, 'total' => 2500],
    ]);
});

test('it only counts the transactions the filters match', function () {
    $groceries = Category::factory()->create(['user_id' => $this->user->id]);
    dayTransaction('2025-11-12', -1500, attributes: ['category_id' => $groceries->id]);
    dayTransaction('2025-11-12', -9900);
    dayTransaction('2025-11-11', -250);

    expect(dayTotalsFor(['category_ids' => [$groceries->id]]))->toBe([
        '2025-11-12' => ['count' => 1, 'total' => -1500],
    ]);
});

test('it leaves out other users transactions on the same day', function () {
    dayTransaction('2025-11-12', -1500);
    $stranger = User::factory()->create();
    Transaction::factory()->create([
        'user_id' => $stranger->id,
        'account_id' => Account::factory()->create(['user_id' => $stranger->id])->id,
        'transaction_date' => '2025-11-12',
        'amount' => -99999,
    ]);

    expect(dayTotalsFor())->toBe([
        '2025-11-12' => ['count' => 1, 'total' => -1500],
    ]);
});

test('it converts each currency into the user currency at the rate of its own day', function () {
    ExchangeRate::factory()->create([
        'base_currency' => 'eur',
        'date' => '2025-11-11',
        'rates' => ['eur' => 1.0, 'usd' => 2.0],
    ]);
    ExchangeRate::factory()->create([
        'base_currency' => 'eur',
        'date' => '2025-11-12',
        'rates' => ['eur' => 1.0, 'usd' => 4.0],
    ]);
    dayTransaction('2025-11-12', -1000);
    dayTransaction('2025-11-12', -8000, 'USD');
    dayTransaction('2025-11-12', -4000, 'USD');
    dayTransaction('2025-11-11', -8000, 'USD');

    expect(dayTotalsFor())->toBe([
        '2025-11-11' => ['count' => 1, 'total' => -4000],
        '2025-11-12' => ['count' => 3, 'total' => -4000],
    ]);
});

test('a day holding an amount with no rate has no total', function () {
    ExchangeRate::factory()->create([
        'base_currency' => 'eur',
        'date' => '2025-11-12',
        'rates' => ['eur' => 1.0, 'usd' => 2.0],
    ]);
    dayTransaction('2025-11-12', -1000);
    dayTransaction('2025-11-12', -1000, 'USD');
    dayTransaction('2025-11-12', -1000, 'GBP');
    dayTransaction('2025-11-11', -250);

    expect(dayTotalsFor())->toBe([
        '2025-11-11' => ['count' => 1, 'total' => -250],
        '2025-11-12' => ['count' => 3, 'total' => null],
    ]);
});

test('a split counts its parts, not the original they replaced', function () {
    $original = dayTransaction('2025-11-12', -5340, attributes: ['category_id' => null]);

    actingAs($this->user)->postJson("/transactions/{$original->id}/split", [
        'splits' => [['amount' => -3490], ['amount' => -1850]],
    ])->assertCreated();

    expect(dayTotalsFor())->toBe([
        '2025-11-12' => ['count' => 2, 'total' => -5340],
    ]);
});

/**
 * A transaction split into parts, each a category and an amount in cents,
 * with every part carrying the given labels. Returns the parts.
 *
 * @param  list<array{0: Category, 1: int}>  $parts
 * @param  list<Label>  $labels
 * @return Collection<int, Transaction>
 */
function daySplitParts(string $date, array $parts, string $currency = 'EUR', array $labels = []): Collection
{
    $transaction = dayTransaction(
        $date,
        array_sum(array_column($parts, 1)),
        $currency,
        ['category_id' => null],
    );

    $labelIds = array_map(fn (Label $label): string => $label->id, $labels);

    return splitIntoParts($transaction, array_map(fn (array $part): array => [
        'amount' => $part[1],
        'category_id' => $part[0]->id,
        'label_ids' => $labelIds,
    ], $parts));
}

test('a provider outage costs the page one attempt and keeps the days that have a rate', function () {
    ExchangeRate::factory()->create([
        'base_currency' => 'eur',
        'date' => '2025-11-09',
        'rates' => ['eur' => 1.0, 'usd' => 2.0],
    ]);
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;

        throw new ConnectionException('cURL error 28: Operation timed out');
    });

    dayTransaction('2025-11-12', -1000, 'USD');
    dayTransaction('2025-11-11', -1000, 'USD');
    dayTransaction('2025-11-10', -1000, 'USD');
    dayTransaction('2025-11-10', -700);
    dayTransaction('2025-11-09', -1000, 'USD');
    dayTransaction('2025-11-08', -250);

    expect(dayTotalsFor())->toBe([
        '2025-11-08' => ['count' => 1, 'total' => -250],
        '2025-11-09' => ['count' => 1, 'total' => -500],
        '2025-11-10' => ['count' => 2, 'total' => null],
        '2025-11-11' => ['count' => 1, 'total' => null],
        '2025-11-12' => ['count' => 1, 'total' => null],
    ])->and($calls)->toBe(2);
});

test('under a category filter the day adds only the matching parts of a split, in each currency', function () {
    ExchangeRate::factory()->create([
        'base_currency' => 'eur',
        'date' => '2025-11-12',
        'rates' => ['eur' => 1.0, 'usd' => 2.0],
    ]);
    $groceries = Category::factory()->create(['user_id' => $this->user->id]);
    $home = Category::factory()->create(['user_id' => $this->user->id]);

    daySplitParts('2025-11-12', [[$groceries, -3000], [$home, -7000]]);
    daySplitParts('2025-11-12', [[$groceries, -4000], [$home, -6000]], 'USD');
    dayTransaction('2025-11-12', -500, attributes: ['category_id' => $groceries->id]);
    dayTransaction('2025-11-12', -9900, attributes: ['category_id' => $home->id]);

    // 3000 + 500 in euros, and 4000 dollars at 2 to the euro: the second
    // category's parts and its unsplit row stay out. Two parts and one row
    // are listed, so three.
    expect(dayTotalsFor(['category_ids' => [$groceries->id]]))->toBe([
        '2025-11-12' => ['count' => 3, 'total' => -5500],
    ]);
});

test('under a category type filter the day adds only the parts of that type', function () {
    $groceries = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
    $piggyBank = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Savings]);
    daySplitParts('2025-11-12', [[$groceries, -7000], [$piggyBank, -3000]]);
    dayTransaction('2025-11-12', -500, attributes: ['category_id' => $piggyBank->id]);
    dayTransaction('2025-11-12', -9900, attributes: ['category_id' => $groceries->id]);

    expect(dayTotalsFor(['category_types' => 'savings']))->toBe([
        '2025-11-12' => ['count' => 2, 'total' => -3500],
    ]);
});

test('a category type narrows the parts a label keeps', function () {
    $groceries = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
    $piggyBank = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Savings]);
    $trip = Label::factory()->create(['user_id' => $this->user->id]);
    daySplitParts('2025-11-12', [[$groceries, -7000], [$piggyBank, -3000]], labels: [$trip]);

    expect(dayTotalsFor(['label_ids' => [$trip->id], 'category_types' => 'savings']))->toBe([
        '2025-11-12' => ['count' => 1, 'total' => -3000],
    ]);
});

test('a filter on a parent category keeps the parts of its subcategories', function () {
    $food = Category::factory()->create(['user_id' => $this->user->id]);
    $groceries = Category::factory()->create(['user_id' => $this->user->id, 'parent_id' => $food->id]);
    $home = Category::factory()->create(['user_id' => $this->user->id]);
    daySplitParts('2025-11-12', [[$groceries, -3000], [$home, -7000]]);

    expect(dayTotalsFor(['category_ids' => [$food->id]]))->toBe([
        '2025-11-12' => ['count' => 1, 'total' => -3000],
    ]);
});

test('a label on every part of a split keeps every part', function () {
    $groceries = Category::factory()->create(['user_id' => $this->user->id]);
    $home = Category::factory()->create(['user_id' => $this->user->id]);
    $trip = Label::factory()->create(['user_id' => $this->user->id]);
    daySplitParts('2025-11-12', [[$groceries, -3000], [$home, -7000]], labels: [$trip]);
    daySplitParts('2025-11-12', [[$groceries, -100], [$home, -200]]);

    expect(dayTotalsFor(['label_ids' => [$trip->id]]))->toBe([
        '2025-11-12' => ['count' => 2, 'total' => -10000],
    ]);
});

test('a category and a label filter add the parts either one keeps', function () {
    $groceries = Category::factory()->create(['user_id' => $this->user->id]);
    $home = Category::factory()->create(['user_id' => $this->user->id]);
    $trip = Label::factory()->create(['user_id' => $this->user->id]);
    daySplitParts('2025-11-12', [[$groceries, -3000], [$home, -7000]]);
    daySplitParts('2025-11-12', [[$home, -100], [$home, -200]], labels: [$trip]);

    expect(dayTotalsFor(['category_ids' => [$groceries->id], 'label_ids' => [$trip->id]]))->toBe([
        '2025-11-12' => ['count' => 3, 'total' => -3300],
    ]);
});

test('the day total under a category filter adds up what the CSV export writes', function () {
    $groceries = Category::factory()->create(['user_id' => $this->user->id]);
    $home = Category::factory()->create(['user_id' => $this->user->id]);
    daySplitParts('2025-11-12', [[$groceries, -3000], [$home, -7000]]);
    dayTransaction('2025-11-12', -500, attributes: ['category_id' => $groceries->id]);

    $filters = ['category_ids' => [$groceries->id]];
    $total = dayTotalsFor($filters)['2025-11-12']['total'];

    $exported = actingAs($this->user)
        ->post(route('transactions.export'), $filters)
        ->assertOk()
        ->streamedContent();
    $rows = array_slice(explode("\n", trim(ltrim($exported, "\u{FEFF}"))), 1);
    $amounts = array_map(fn (string $row): float => (float) str_getcsv($row, escape: '')[2], $rows);

    expect((int) round(array_sum($amounts) * 100))->toBe($total);
});

test('under a cashflow block filter the day adds only the parts in the block', function () {
    $this->account->update(['type' => AccountType::Checking]);
    $savings = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Savings]);
    $expense = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
    daySplitParts('2025-11-12', [[$savings, -3000], [$expense, -7000]]);

    expect(dayTotalsFor([
        'date_from' => '2025-11-01',
        'date_to' => '2025-11-30',
        'cashflow_block' => 'saved',
    ]))->toBe([
        '2025-11-12' => ['count' => 1, 'total' => -3000],
    ]);
});

test('a day cut by the pagination shows its whole figure on both pages', function () {
    dayTransaction('2025-11-12', -100);
    foreach (range(1, 14) as $ignored) {
        dayTransaction('2025-11-11', -1000);
    }
    dayTransaction('2025-11-10', -5);

    $firstPage = actingAs($this->user)
        ->get(route('transactions.index', ['per_page' => 10]))
        ->viewData('page')['props'];

    expect($firstPage['transactions']['data'])->toHaveCount(10)
        ->and($firstPage['dayTotals'])->toBe([
            '2025-11-12' => ['count' => 1, 'total' => -100],
            '2025-11-11' => ['count' => 14, 'total' => -14000],
        ]);

    $nextCursor = $firstPage['transactions']['next_cursor'];

    expect(dayTotalsFor(['per_page' => 10, 'cursor' => $nextCursor]))->toBe([
        '2025-11-10' => ['count' => 1, 'total' => -5],
        '2025-11-11' => ['count' => 14, 'total' => -14000],
    ]);
});

test('a bookmarked sort is ignored: the list stays by date and carries its day totals', function () {
    dayTransaction('2025-11-12', -1500);

    expect(dayTotalsFor(['sort' => '-amount']))->toBe([
        '2025-11-12' => ['count' => 1, 'total' => -1500],
    ]);
});

test('a partial load of the transactions brings the day totals asked beside them', function () {
    dayTransaction('2025-11-12', -1500);

    $version = actingAs($this->user)->get(route('transactions.index'))->viewData('page')['version'];

    actingAs($this->user)
        ->get(route('transactions.index'), [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => $version,
            'X-Inertia-Partial-Data' => 'transactions,dayTotals',
            'X-Inertia-Partial-Component' => 'transactions/index',
        ])
        ->assertOk()
        ->assertJsonPath('props.dayTotals', ['2025-11-12' => ['count' => 1, 'total' => -1500]])
        ->assertJsonMissingPath('props.categories');
});

test('a day adds up the user share of each transaction, as its rows show it', function () {
    $sharedAccount = Account::factory()->create(['user_id' => $this->user->id, 'ownership_percentage' => 50]);

    dayTransaction('2025-11-12', -2536, attributes: ['ownership_percentage' => 50]);
    dayTransaction('2025-11-12', -1910);
    dayTransaction('2025-11-12', -1000, attributes: ['account_id' => $sharedAccount->id]);
    dayTransaction('2025-11-12', -3000, attributes: ['account_id' => $sharedAccount->id, 'ownership_percentage' => 100]);
    dayTransaction('2025-11-12', -9900, attributes: ['ownership_percentage' => 0]);

    expect(dayTotalsFor())->toBe([
        '2025-11-12' => ['count' => 5, 'total' => -1268 - 1910 - 500 - 3000],
    ]);
});

test('a share in another currency is weighed before its day converts it', function () {
    ExchangeRate::factory()->create([
        'base_currency' => 'eur',
        'date' => '2025-11-12',
        'rates' => ['eur' => 1.0, 'usd' => 2.0],
    ]);
    dayTransaction('2025-11-12', -1000);
    dayTransaction('2025-11-12', -8000, 'USD', ['ownership_percentage' => 25]);

    expect(dayTotalsFor())->toBe([
        '2025-11-12' => ['count' => 2, 'total' => -1000 - 1000],
    ]);
});

test('filters that read transaction columns by bare name still apply beside the account share', function () {
    $sharedAccount = Account::factory()->create(['user_id' => $this->user->id, 'ownership_percentage' => 50]);
    $groceries = Category::factory()->create(['user_id' => $this->user->id]);

    dayTransaction('2025-11-12', -2000, attributes: ['account_id' => $sharedAccount->id, 'category_id' => $groceries->id, 'description' => 'Market']);
    dayTransaction('2025-11-12', -9900, attributes: ['category_id' => $groceries->id, 'description' => 'Market']);
    dayTransaction('2025-11-12', -500, attributes: ['account_id' => $sharedAccount->id, 'description' => 'Other']);

    expect(dayTotalsFor([
        'account_ids' => [$sharedAccount->id],
        'category_ids' => [$groceries->id],
        'search' => 'Market',
        'amount_max' => -1,
        'date_from' => '2025-11-01',
        'date_to' => '2025-11-30',
    ]))->toBe([
        '2025-11-12' => ['count' => 1, 'total' => -1000],
    ]);
});

test('every other filter still applies beside the account share', function () {
    $sharedAccount = Account::factory()->create(['user_id' => $this->user->id, 'ownership_percentage' => 50]);
    $groceries = Category::factory()->create(['user_id' => $this->user->id, 'type' => 'expense']);
    $label = Label::factory()->create(['user_id' => $this->user->id]);
    $attributes = [
        'account_id' => $sharedAccount->id,
        'category_id' => $groceries->id,
        'category_source' => 'manual',
        'creditor_name' => 'Corner Market',
        'debtor_name' => 'Me',
    ];

    dayTransaction('2025-11-12', -2000, attributes: $attributes)->labels()->attach($label);
    dayTransaction('2025-11-12', -9900, attributes: [...$attributes, 'creditor_name' => 'Elsewhere'])->labels()->attach($label);

    expect(dayTotalsFor([
        'category_types' => 'expense',
        'category_source' => 'manual',
        'creditor_name' => 'Corner',
        'debtor_name' => 'Me',
        'label_ids' => [$label->id],
        'amount_min' => -50,
    ]))->toBe([
        '2025-11-12' => ['count' => 1, 'total' => -1000],
    ]);
});
