<?php

use App\Enums\AccountType;
use App\Enums\BudgetPeriodType;
use App\Enums\CategoryType;
use App\Mcp\Servers\WhisperMoneyServer;
use App\Mcp\Tools\AggregateTransactions;
use App\Mcp\Tools\GetCashflow;
use App\Mcp\Tools\SearchTransactions;
use App\Mcp\Tools\SpendingByCategory;
use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\Category;
use App\Models\Label;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BudgetTransactionService;
use App\Services\CategorySpendingService;
use App\Services\LabelSpendingService;
use App\Services\PeriodComparator;
use App\Services\Transactions\TransactionAggregator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\withHeaders;

/*
 * One month of a user with a fully owned account and a 50 % one, where some
 * rows carry their own share. Every screen that weighs by ownership must give
 * the same figure to the cent, worked out here row by row; the transactions
 * list shows each row's full amount beside its share, and its day headers and
 * filter summary add up the shares, as upstream does since #1670.
 */

beforeEach(function () {
    Http::fake();
    $this->travelTo(Carbon::parse('2026-05-20 12:00:00'));
    $this->withoutVite();
});

/**
 * @return array{from: string, to: string}
 */
function coherenceMonth(): array
{
    return ['from' => '2026-05-01', 'to' => '2026-05-31'];
}

/**
 * The month's rows: account, category, full amount, day, whether the trip
 * label is on it, the share set on it (null keeps the account's) and the edit
 * that sets it. The split row is split into `parts` once its share is set, so
 * the parts inherit it. Amounts are picked so that rounding each row differs
 * from rounding a total: with the shares set, two trip rows and both catch-all
 * parts each weigh to an amount ending in half a cent.
 *
 * @return array<string, array{account: string, category: string, amount: int, date: string, trip: bool, share: int|float|null, via: ?string, parts?: list<int>}>
 */
function coherenceRows(): array
{
    return [
        'salary at 30' => ['account' => 'half', 'category' => 'salary', 'amount' => 300_001, 'date' => '2026-05-01', 'trip' => false, 'share' => 30, 'via' => 'bulk'],
        'groceries at 50' => ['account' => 'full', 'category' => 'groceries', 'amount' => -1_001, 'date' => '2026-05-03', 'trip' => false, 'share' => 50, 'via' => 'single'],
        'its twin at 50' => ['account' => 'full', 'category' => 'groceries', 'amount' => -1_001, 'date' => '2026-05-03', 'trip' => false, 'share' => 50, 'via' => 'bulk'],
        'groceries at 25' => ['account' => 'half', 'category' => 'groceries', 'amount' => -2_003, 'date' => '2026-05-05', 'trip' => false, 'share' => 25, 'via' => 'bulk'],
        'dinner at 100' => ['account' => 'half', 'category' => 'dining', 'amount' => -3_001, 'date' => '2026-05-06', 'trip' => true, 'share' => 100, 'via' => 'single'],
        'dinner at 0' => ['account' => 'full', 'category' => 'dining', 'amount' => -999, 'date' => '2026-05-07', 'trip' => true, 'share' => 0, 'via' => 'bulk'],
        'groceries at 12.5' => ['account' => 'full', 'category' => 'groceries', 'amount' => -2_004, 'date' => '2026-05-08', 'trip' => false, 'share' => 12.5, 'via' => 'single'],
        'groceries inheriting 100' => ['account' => 'full', 'category' => 'groceries', 'amount' => -4_321, 'date' => '2026-05-09', 'trip' => false, 'share' => null, 'via' => null],
        'dinner inheriting 50' => ['account' => 'half', 'category' => 'dining', 'amount' => -1_235, 'date' => '2026-05-10', 'trip' => true, 'share' => null, 'via' => null],
        'trip lunch at 50' => ['account' => 'full', 'category' => 'dining', 'amount' => -1_001, 'date' => '2026-05-11', 'trip' => true, 'share' => 50, 'via' => 'bulk'],
        'split dinner at 25' => ['account' => 'half', 'category' => 'dining', 'amount' => -5_004, 'date' => '2026-05-12', 'trip' => false, 'share' => 25, 'via' => 'single', 'parts' => [-2_002, -3_002]],
    ];
}

/**
 * Half away from zero on each row, in hundredths of a percent.
 */
function coherenceWeigh(int $amount, int $hundredths): int
{
    $weighed = intdiv(abs($amount) * $hundredths + 5_000, 10_000);

    return $amount < 0 ? -$weighed : $weighed;
}

/**
 * Every weighed figure of the month, worked out row by row from
 * {@see coherenceRows()}: with each row's own share, or with its account's
 * alone. A split counts as its parts either way; at the accounts' shares they
 * add up to what the unsplit row weighs.
 *
 * @return array{income: int, expense: int, categories: array<string, int>, 'signed categories': array<string, int>, labels: array<string, int>, budgets: array<string, int>}
 */
function coherenceExpected(bool $ownShares): array
{
    $owned = [];

    foreach (coherenceRows() as $row) {
        $share = $ownShares && $row['share'] !== null ? $row['share'] : ($row['account'] === 'half' ? 50 : 100);

        foreach ($row['parts'] ?? [$row['amount']] as $amount) {
            $owned[] = [...$row, 'owned' => coherenceWeigh($amount, (int) round($share * 100))];
        }
    }

    $spent = fn (Closure $counts): int => -array_sum(array_column(array_filter($owned, $counts), 'owned'));
    $groceries = $spent(fn (array $row): bool => $row['category'] === 'groceries');
    $dining = $spent(fn (array $row): bool => $row['category'] === 'dining');
    $income = -$spent(fn (array $row): bool => $row['category'] === 'salary');
    $trip = $spent(fn (array $row): bool => $row['trip']);

    return [
        'income' => $income,
        'expense' => $groceries + $dining,
        'categories' => ['dining' => $dining, 'groceries' => $groceries],
        'signed categories' => ['dining' => -$dining, 'groceries' => -$groceries, 'salary' => $income],
        'labels' => ['trip' => $trip],
        'budgets' => [
            'catch-all' => $spent(fn (array $row): bool => $row['category'] === 'dining' && ! $row['trip']),
            'groceries' => $groceries,
            'trip' => $trip,
        ],
    ];
}

function coherenceBudget(Budget $budget): BudgetPeriod
{
    return BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => '2026-05-01',
        'end_date' => '2026-05-31',
        'allocated_amount' => 50_000,
    ]);
}

/**
 * The user, signed in, and the month of
 * {@see coherenceRows()} booked and assigned to its budgets, no share set yet.
 *
 * @return array{user: User, categories: array<string, Category>, trip: Label, periods: array<string, BudgetPeriod>, transactions: array<string, Transaction>}
 */
function coherenceBook(): array
{
    $user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    test()->actingAs($user);

    $accounts = array_map(fn (int $share): Account => Account::factory()->create([
        'user_id' => $user->id,
        'type' => AccountType::Checking,
        'currency_code' => 'EUR',
        'ownership_percentage' => $share,
    ]), ['full' => 100, 'half' => 50]);
    $categories = array_map(fn (CategoryType $type): Category => Category::factory()->create(['user_id' => $user->id, 'type' => $type]), [
        'groceries' => CategoryType::Expense,
        'dining' => CategoryType::Expense,
        'salary' => CategoryType::Income,
    ]);
    $trip = Label::factory()->create(['user_id' => $user->id]);
    $monthly = ['user_id' => $user->id, 'period_type' => BudgetPeriodType::Monthly, 'period_start_day' => 1];
    $periods = [
        'catch-all' => coherenceBudget(Budget::factory()->catchAll()->create($monthly)),
        'groceries' => coherenceBudget(Budget::factory()->forCategories($categories['groceries'])->create($monthly)),
        'trip' => coherenceBudget(Budget::factory()->forLabels($trip)->create($monthly)),
    ];

    $transactions = array_map(function (array $row) use ($user, $accounts, $categories, $trip): Transaction {
        $transaction = Transaction::factory()->plaintext()->create([
            'user_id' => $user->id,
            'account_id' => $accounts[$row['account']]->id,
            'category_id' => $categories[$row['category']]->id,
            'amount' => $row['amount'],
            'currency_code' => 'EUR',
            'transaction_date' => $row['date'],
        ]);

        if ($row['trip']) {
            $transaction->labels()->attach($trip->id);
        }

        return $transaction;
    }, coherenceRows());

    app(BudgetTransactionService::class)->assignTransactions(array_values($transactions), notify: false);

    return compact('user', 'categories', 'trip', 'periods', 'transactions');
}

/**
 * Set every share of {@see coherenceRows()} through the web edits, one by one
 * or in bulk as the row says, then split the split row. Returns the book with
 * the parts in place of the original.
 *
 * @param  array<string, mixed>  $book
 * @return array<string, mixed>
 */
function coherenceSetShares(array $book): array
{
    $rows = collect(coherenceRows());

    $rows->where('via', 'single')->each(fn (array $row, string $name) => test()
        ->patchJson(route('transactions.update', $book['transactions'][$name]), ['ownership_percentage' => $row['share']])
        ->assertOk());

    $rows->where('via', 'bulk')
        ->groupBy(fn (array $row): string => (string) $row['share'], preserveKeys: true)
        ->each(fn (Collection $group) => test()->patchJson(route('transactions.bulk-update'), [
            'transaction_ids' => $group->keys()->map(fn (string $name): string => $book['transactions'][$name]->id)->all(),
            'ownership_percentage' => $group->first()['share'],
        ])->assertOk());

    $split = 'split dinner at 25';
    $parts = splitIntoParts($book['transactions'][$split]->fresh(), array_map(fn (int $amount): array => [
        'amount' => $amount,
        'category_id' => $book['categories']['dining']->id,
    ], coherenceRows()[$split]['parts']));

    expect($parts->map(fn (Transaction $part): ?float => $part->fresh()->ownership_percentage)->all())->toBe([25.0, 25.0]);

    unset($book['transactions'][$split]);
    $parts->values()->each(function (Transaction $part, int $position) use (&$book, $split): void {
        $book['transactions']["{$split}, part ".($position + 1)] = $part;
    });

    return $book;
}

/**
 * Put every share back to the account's: two rows by the single edit, the
 * rest, the split's parts included, by one bulk edit.
 *
 * @param  array<string, mixed>  $book
 */
function coherenceResetShares(array $book): void
{
    $single = ['groceries at 50', 'groceries at 12.5'];

    foreach ($single as $name) {
        test()->patchJson(route('transactions.update', $book['transactions'][$name]), ['ownership_percentage' => null])->assertOk();
    }

    test()->patchJson(route('transactions.bulk-update'), [
        'transaction_ids' => collect($book['transactions'])->except($single)->map->id->values()->all(),
        'ownership_percentage' => null,
    ])->assertOk();

    expect(Transaction::query()->whereNotNull('ownership_percentage')->exists())->toBeFalse();
}

/**
 * A share as a number to compare strictly: null (no share) never equals 0.
 */
function coherenceShare(int|float|string|null $share): ?float
{
    return $share === null ? null : (float) $share;
}

/**
 * $rows keyed by the book's name for the id under $idKey, sorted by name.
 *
 * @param  array<string, Category|Label|BudgetPeriod>  $named
 * @param  iterable<array<string, mixed>>  $rows
 * @return array<string, int>
 */
function coherenceByName(array $named, iterable $rows, string $idKey, string $amountKey): array
{
    $names = array_flip(array_map(fn ($model): string => $model->id, $named));
    $byName = [];

    foreach ($rows as $row) {
        $byName[$names[$row[$idKey]]] = (int) $row[$amountKey];
    }

    ksort($byName);

    return $byName;
}

/**
 * Inertia props of a page as the browser gets them; with $only, a partial
 * reload of those props, which is how deferred props arrive.
 *
 * @return array<string, mixed>
 */
function coherenceProps(string $url, string $component, ?string $only = null): array
{
    return test()->get($url, [
        'X-Inertia' => 'true',
        ...($only === null ? [] : ['X-Inertia-Partial-Component' => $component, 'X-Inertia-Partial-Data' => $only]),
    ])->assertOk()->json('props');
}

/**
 * What the transactions page lists for the month: its rows, its day headers
 * and its filter summary.
 *
 * @return array{rows: list<array<string, mixed>>, days: array<string, array{count: int, total: ?int}>, summary: array<string, mixed>}
 */
function coherenceTransactionsPage(): array
{
    $url = route('transactions.index', ['date_from' => '2026-05-01', 'date_to' => '2026-05-31']);
    $page = coherenceProps($url, 'transactions/index');

    return [
        'rows' => $page['transactions']['data'],
        'days' => $page['dayTotals'],
        'summary' => coherenceProps($url, 'transactions/index', 'filterSummary')['filterSummary'],
    ];
}

/**
 * The cashflow page's figures and the dashboard's, each by the screen that
 * shows it.
 *
 * @param  array<string, mixed>  $book
 * @return array<string, array<string, mixed>>
 */
function coherenceCashflowAndDashboard(array $book): array
{
    $month = http_build_query(coherenceMonth());
    $summary = test()->getJson("/api/cashflow/summary?{$month}")->assertOk()->json('current');
    $sankey = test()->getJson("/api/cashflow/sankey?{$month}")->assertOk()->json();
    $breakdown = test()->getJson("/api/cashflow/breakdown?{$month}&type=expense")->assertOk()->json();
    $dashboard = coherenceProps(route('dashboard'), 'dashboard', 'cashflowSummary,topCategories,topLabels');
    $categories = $book['categories'];

    return [
        'cashflow summary' => ['income' => $summary['income'], 'expense' => $summary['expense'], 'budgets' => coherenceByName($book['periods'], $summary['budgets'], 'budget_period_id', 'spent')],
        'cashflow sankey' => ['income' => $sankey['total_income'], 'expense' => $sankey['total_expense']],
        'cashflow breakdown' => ['expense' => $breakdown['total'], 'categories' => coherenceByName($categories, $breakdown['data'], 'category_id', 'amount')],
        'dashboard cashflow card' => ['income' => $dashboard['cashflowSummary']['current']['income'], 'expense' => $dashboard['cashflowSummary']['current']['expense']],
        'dashboard monthly spending' => ['expense' => test()->getJson("/api/dashboard/monthly-spending?{$month}")->assertOk()->json('current')],
        'dashboard top categories' => ['expense' => $dashboard['topCategories']['total'], 'categories' => coherenceByName($categories, $dashboard['topCategories']['categories'], 'category_id', 'amount')],
        'dashboard top categories endpoint' => ['categories' => coherenceByName($categories, test()->getJson("/api/dashboard/top-categories?{$month}")->assertOk()->json(), 'category_id', 'amount')],
        'dashboard top labels' => ['labels' => coherenceByName(['trip' => $book['trip']], $dashboard['topLabels'], 'id', 'amount')],
    ];
}

/**
 * The spending services, the transactions analysis drawer, the aggregator
 * and the budgets page.
 *
 * @param  array<string, mixed>  $book
 * @return array<string, array<string, mixed>>
 */
function coherenceSpendingAndBudgets(array $book): array
{
    $user = $book['user'];
    $month = coherenceMonth();
    $analysis = test()->getJson(route('api.transactions.analysis', ['date_from' => $month['from'], 'date_to' => $month['to']]))->assertOk()->json();
    $aggregate = app(TransactionAggregator::class)->aggregate($user, $user->personalSpace()->firstOrFail(), [...$month, 'group_by' => ['category'], 'metrics' => ['sum']]);
    $budgets = collect(coherenceProps(route('budgets.index'), 'budgets/index')['budgets'])
        ->map(fn (array $budget): array => $budget['periods'][0]);

    return [
        'category spending' => ['categories' => coherenceByName($book['categories'], app(CategorySpendingService::class)->forPeriod($user->id, Carbon::parse($month['from']), Carbon::parse($month['to'])->endOfDay()), 'category_id', 'amount')],
        'label spending' => ['labels' => coherenceByName(['trip' => $book['trip']], app(LabelSpendingService::class)->comparedForPeriod($user->id, PeriodComparator::fromRequest($month)), 'id', 'amount')],
        'analysis drawer' => [
            'income' => $analysis['summary']['income'],
            'expense' => $analysis['summary']['expense'],
            'categories' => coherenceByName($book['categories'], $analysis['by_category'], 'category_id', 'amount'),
            'labels' => coherenceByName(['trip' => $book['trip']], $analysis['by_tag'], 'id', 'amount'),
        ],
        'aggregator' => ['signed categories' => coherenceByName($book['categories'], $aggregate['buckets'], 'category_id', 'sum')],
        'budgets page' => ['budgets' => coherenceByName($book['periods'], $budgets, 'id', 'spent_amount')],
        'budget periods' => ['budgets' => array_map(fn (BudgetPeriod $period): int => $period->spentAmount(), $book['periods'])],
    ];
}

/**
 * API v1 and MCP, as a client of each reads them.
 *
 * @param  array<string, mixed>  $book
 * @return array<string, array<string, mixed>>
 */
function coherenceApiAndMcp(array $book): array
{
    $user = $book['user'];
    $month = coherenceMonth();
    forgetSignedInUser();
    $api = withHeaders(apiV1Bearer($user));
    $cashflow = $api->getJson('/api/v1/analytics/cashflow?'.http_build_query($month))->assertOk()->json('data.summary.current');
    $spending = $api->getJson('/api/v1/analytics/spending-by-category?'.http_build_query($month))->assertOk()->json('data');
    $aggregate = $api->getJson('/api/v1/analytics/aggregate?'.http_build_query([...$month, 'group_by' => ['category'], 'metrics' => ['sum']]))->assertOk()->json('data.buckets');
    test()->flushHeaders();
    forgetSignedInUser();

    $mcp = fn (string $tool, array $arguments): array => mcpPayload(WhisperMoneyServer::actingAs($user)->tool($tool, $arguments)->assertOk());
    $mcpCashflow = $mcp(GetCashflow::class, $month)['summary']['current'];
    $mcpSpending = $mcp(SpendingByCategory::class, $month)['categories'];
    $mcpAggregate = $mcp(AggregateTransactions::class, [...$month, 'group_by' => ['category'], 'metrics' => ['sum']])['buckets'];
    forgetSignedInUser();
    test()->actingAs($user);

    $categories = $book['categories'];

    return [
        'API v1 cashflow' => ['income' => $cashflow['income'], 'expense' => $cashflow['expense']],
        'API v1 spending by category' => ['expense' => $spending['total'], 'categories' => coherenceByName($categories, $spending['categories'], 'category_id', 'amount')],
        'API v1 aggregate' => ['signed categories' => coherenceByName($categories, $aggregate, 'category_id', 'sum')],
        'MCP get_cashflow' => ['income' => $mcpCashflow['income'], 'expense' => $mcpCashflow['expense']],
        'MCP spending_by_category' => ['categories' => coherenceByName($categories, $mcpSpending, 'category_id', 'amount')],
        'MCP aggregate_transactions' => ['signed categories' => coherenceByName($categories, $mcpAggregate, 'category_id', 'sum')],
    ];
}

/**
 * Each screen against the figures it shows of $expected, keys and order as
 * the screen has them, so a mismatch names the screen.
 *
 * @param  array<string, array<string, mixed>>  $screens
 * @param  array<string, mixed>  $expected
 */
function coherenceAssertScreens(array $screens, array $expected): void
{
    foreach ($screens as $screen => $shown) {
        expect(array_diff_key($shown, $expected))->toBe([], "{$screen} shows a figure the expectation does not know");
    }

    expect($screens)->toBe(array_map(fn (array $shown): array => array_replace($shown, array_intersect_key($expected, $shown)), $screens));
}

it('lists full amounts with each row\'s share, and its day headers and filter summary add the shares up', function () {
    $book = coherenceSetShares(coherenceBook());
    $rows = coherenceRows();
    $accountShares = ['full' => 100, 'half' => 50];
    $expected = coherenceExpected(ownShares: true);

    $listed = [];
    $days = [];
    $fullAmounts = 0;
    foreach ($book['transactions'] as $name => $transaction) {
        $row = $rows[$name] ?? $rows['split dinner at 25'];
        $share = $row['share'] ?? $accountShares[$row['account']];
        $listed[$transaction->id] = [$transaction->amount, coherenceShare($row['share']), coherenceShare($share)];
        $days[$row['date']] = ($days[$row['date']] ?? 0) + coherenceWeigh($transaction->amount, (int) round($share * 100));
        $fullAmounts += $transaction->amount;
    }
    ksort($days);

    $page = coherenceTransactionsPage();

    expect(collect($page['rows'])->mapWithKeys(fn (array $row): array => [$row['id'] => [$row['amount'], coherenceShare($row['ownership_percentage']), coherenceShare($row['effective_ownership_percentage'])]])->sortKeys()->all())
        ->toBe(collect($listed)->sortKeys()->all())
        ->and(collect($page['days'])->map(fn (array $day): ?int => $day['total'])->sortKeys()->all())->toBe($days)
        ->and($page['summary']['count'])->toBe(count($listed))
        ->and($page['summary']['total'])->toBe(array_sum($days))
        ->and($page['summary']['total'])->toBe($expected['income'] - $expected['expense'])
        ->and(array_sum(array_column($page['rows'], 'amount')))->toBe($fullAmounts)
        ->and($fullAmounts)->not->toBe(array_sum($days));
});

it('gives the same weighed figures on the cashflow page and the dashboard', function () {
    $book = coherenceSetShares(coherenceBook());

    coherenceAssertScreens(coherenceCashflowAndDashboard($book), coherenceExpected(ownShares: true));
});

it('gives the same weighed figures in the spending services, the analysis drawer, the aggregator and the budgets', function () {
    $book = coherenceSetShares(coherenceBook());

    coherenceAssertScreens(coherenceSpendingAndBudgets($book), coherenceExpected(ownShares: true));
});

it('gives the same weighed figures over API v1 and MCP, whose rows still carry no share', function () {
    $book = coherenceSetShares(coherenceBook());
    $user = $book['user'];
    $hidden = ['ownership_percentage', 'effective_ownership_percentage'];

    coherenceAssertScreens(coherenceApiAndMcp($book), coherenceExpected(ownShares: true));

    forgetSignedInUser();
    $apiRows = withHeaders(apiV1Bearer($user))->getJson('/api/v1/transactions')->assertOk()->json('data');
    $searched = mcpPayload(WhisperMoneyServer::actingAs($user)->tool(SearchTransactions::class, coherenceMonth())->assertOk())['transactions'];

    $fullAmounts = collect($book['transactions'])->mapWithKeys(fn (Transaction $transaction): array => [$transaction->id => $transaction->amount])->sortKeys()->all();
    $amountsOf = fn (array $rows): array => collect($rows)->mapWithKeys(fn (array $row): array => [$row['id'] => $row['amount']])->sortKeys()->all();

    expect($apiRows)->toHaveCount(count($book['transactions']))
        ->and($searched)->toHaveCount(count($book['transactions']))
        ->and($amountsOf($apiRows))->toBe($fullAmounts)
        ->and($amountsOf($searched))->toBe($fullAmounts);

    foreach ([...$apiRows, ...$searched] as $row) {
        expect(array_intersect($hidden, array_keys($row)))->toBe([]);
    }
});

it('brings every figure and budget snapshot back to where it started once every share is reset', function () {
    $book = coherenceBook();
    $read = fn (array $book): array => [
        ...coherenceCashflowAndDashboard($book),
        ...coherenceSpendingAndBudgets($book),
        ...coherenceApiAndMcp($book),
    ];
    $baseline = $read($book);
    $baselineList = coherenceTransactionsPage();
    coherenceAssertScreens($baseline, coherenceExpected(ownShares: false));

    $book = coherenceSetShares($book);
    expect($read($book))->not->toBe($baseline);

    coherenceResetShares($book);

    expect($read($book))->toBe($baseline)
        ->and(coherenceTransactionsPage()['summary']['total'])->toBe($baselineList['summary']['total']);
});
