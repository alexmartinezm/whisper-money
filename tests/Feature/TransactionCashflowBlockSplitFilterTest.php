<?php

use App\Enums\AccountType;
use App\Enums\CashflowBlock;
use App\Enums\CategoryType;
use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\Category;
use App\Models\Label;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CashflowBlockQuery;
use App\Services\Concerns\ConvertsTransactionCurrency;
use App\Services\ExchangeRateService;
use App\Services\PeriodComparator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

/*
 * Split parts in the cashflow block filter: each part is a row of its own,
 * listed under the block its own category and labels put it in, and each
 * block's figure counts the rows listed under it.
 */

beforeEach(function () {
    Http::fake();

    $this->travelTo(now()->setDate(2026, 10, 15)->startOfDay());

    $this->user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $this->checking = Account::factory()->create(['user_id' => $this->user->id, 'currency_code' => 'EUR', 'type' => AccountType::Checking]);
    $this->savingsAccount = Account::factory()->create(['user_id' => $this->user->id, 'currency_code' => 'EUR', 'type' => AccountType::Savings]);
    $this->actingAs($this->user);
});

function splitBlockCategory(CategoryType $type): Category
{
    return Category::factory()->create(['user_id' => test()->user->id, 'type' => $type]);
}

function splitBlockBudget(Budget $budget): void
{
    BudgetPeriod::factory()->create(['budget_id' => $budget->id, 'start_date' => '2026-10-01', 'end_date' => '2026-10-31', 'allocated_amount' => 50000]);
}

/**
 * An October transaction, unsplit.
 *
 * @param  array<string, mixed>  $attributes
 */
function splitBlockTransaction(?Category $category, int $amount, ?Label $label = null, ?Account $account = null, string $date = '2026-10-10', array $attributes = []): Transaction
{
    $transaction = Transaction::factory()->create([
        'user_id' => test()->user->id,
        'account_id' => ($account ?? test()->checking)->id,
        'category_id' => $category?->id,
        'amount' => $amount,
        'currency_code' => 'EUR',
        'transaction_date' => $date,
        ...$attributes,
    ]);

    if ($label) {
        $transaction->labels()->attach($label);
    }

    return $transaction;
}

/**
 * An October transaction split into parts, one per [category, amount], each
 * part carrying $label when one is given. Returns the parts, in that order.
 *
 * @param  list<array{0: Category, 1: int}>  $parts
 * @return list<Transaction>
 */
function splitBlockParts(array $parts, ?Label $label = null, ?Account $account = null, string $date = '2026-10-10'): array
{
    $original = splitBlockTransaction(null, array_sum(array_column($parts, 1)), account: $account, date: $date);

    return splitIntoParts($original, array_map(fn (array $part): array => [
        'amount' => $part[1],
        'category_id' => $part[0]->id,
        'label_ids' => $label ? [$label->id] : [],
    ], $parts))->all();
}

/**
 * A split whose parts move money both ways, which the splitter refuses, built
 * row by row: the parts point at the original, which is then soft-deleted.
 * Returns the parts, in that order.
 *
 * @param  list<array{0: Category, 1: int}>  $parts
 * @return list<Transaction>
 */
function splitBlockPartsByHand(array $parts, ?Label $label = null): array
{
    $original = splitBlockTransaction(null, array_sum(array_column($parts, 1)));
    $made = array_map(
        fn (array $part): Transaction => splitBlockTransaction($part[0], $part[1], $label, attributes: ['split_parent_id' => $original->id]),
        $parts,
    );
    $original->deleteQuietly();

    return $made;
}

/**
 * A month of split parts and unsplit transactions over every block, with
 * fixed and variable budgets tracking categories and labels. Each part is
 * keyed by its split's name and its own category.
 *
 * @return array<string, Transaction>
 */
function seedSplitCashflowMonth(): array
{
    $rent = splitBlockCategory(CategoryType::Expense);
    $food = splitBlockCategory(CategoryType::Expense);
    $shopping = splitBlockCategory(CategoryType::Expense);
    $salary = splitBlockCategory(CategoryType::Income);
    $savings = splitBlockCategory(CategoryType::Savings);
    $investments = splitBlockCategory(CategoryType::Investment);
    $subscriptions = Label::factory()->create(['user_id' => test()->user->id]);
    $holidays = Label::factory()->create(['user_id' => test()->user->id]);
    $userId = test()->user->id;

    splitBlockBudget(Budget::factory()->monthly()->fixed()->forCategories($rent)->create(['user_id' => $userId]));
    splitBlockBudget(Budget::factory()->monthly()->fixed()->forLabels($subscriptions)->create(['user_id' => $userId]));
    splitBlockBudget(Budget::factory()->monthly()->forCategories($food)->create(['user_id' => $userId]));
    splitBlockBudget(Budget::factory()->monthly()->forLabels($holidays)->create(['user_id' => $userId]));
    splitBlockBudget(Budget::factory()->monthly()->catchAll()->create(['user_id' => $userId]));

    $named = fn (string $split, array $names, array $parts): array => array_combine(
        array_map(fn (string $name): string => "{$split}.{$name}", $names),
        $parts,
    );

    return [
        ...$named('rent_and_shopping', ['rent', 'shopping'], splitBlockParts([[$rent, -60000], [$shopping, -4000]])),
        ...$named('savings_and_food', ['savings', 'food'], splitBlockParts([[$savings, -10000], [$food, -2000]])),
        ...$named('holiday_salary_and_shopping', ['salary', 'shopping'], splitBlockPartsByHand([[$salary, 20000], [$shopping, -3000]], $holidays)),
        ...$named('subscription_food_and_shopping', ['food', 'shopping'], splitBlockParts([[$food, -1500], [$shopping, -500]], $subscriptions)),
        ...$named('rent_and_food', ['rent', 'food'], splitBlockParts([[$rent, -1000], [$food, -1000]])),
        ...$named('investments_and_shopping', ['investments', 'shopping'], splitBlockParts([[$investments, -2000], [$shopping, -1000]])),
        ...$named('savings_account_legs', ['savings', 'investments'], splitBlockParts([[$savings, 5000], [$investments, 3000]], account: test()->savingsAccount)),
        'rent' => splitBlockTransaction($rent, -80000),
        'food' => splitBlockTransaction($food, -5000),
        'uncategorized_out' => splitBlockTransaction(null, -600),
        'shopping_refund' => splitBlockTransaction($shopping, 1000),
        'savings_leg' => splitBlockTransaction($savings, 10000, account: test()->savingsAccount),
        'to_investments' => splitBlockTransaction($investments, -7000),
    ];
}

/**
 * @return list<string>
 */
function idsListedInBlock(CashflowBlock $block): array
{
    return collect(test()->get(route('transactions.index', ['cashflow_block' => $block->value, 'date_from' => '2026-10-01', 'date_to' => '2026-10-31', 'per_page' => 100]))
        ->assertOk()
        ->original->getData()['page']['props']['transactions']['data'])
        ->pluck('id')->sort()->values()->all();
}

/**
 * @param  array<string, Transaction>  $seeded
 * @return list<string>
 */
function splitSeededIds(array $seeded, string ...$names): array
{
    return collect($names)->map(fn (string $name): string => $seeded[$name]->id)->sort()->values()->all();
}

/**
 * The rows the cashflow summary reads among the given transactions, each with
 * the amount it adds to a figure.
 *
 * @param  list<string>  $ids
 * @return Collection<int, array{posting: Transaction, amount: int}>
 */
function cashflowPostingsOf(array $ids): Collection
{
    $reader = new class(app(ExchangeRateService::class))
    {
        use ConvertsTransactionCurrency;

        public function __construct(private ExchangeRateService $exchangeRateService) {}

        /**
         * @param  Collection<int, Transaction>  $transactions
         * @return Collection<int, array{posting: Transaction, amount: int}>
         */
        public function read(Collection $transactions): Collection
        {
            return $transactions
                ->map(fn (Transaction $posting): array => ['posting' => $posting, 'amount' => $this->convertTransactionAmount($posting, 'EUR')])
                ->values();
        }
    };

    return $reader->read(Transaction::query()
        ->whereIn('transactions.id', $ids)
        ->countingTowardsTotals()
        ->with(['account', 'category', 'labels:id'])
        ->get());
}

/**
 * @return Collection<int, array{posting: Transaction, amount: int}>
 */
function postingsInBlock(Collection $postings, CashflowBlock $block): Collection
{
    $blocks = app(CashflowBlockQuery::class);
    $tracked = $blocks->trackedIds(test()->user->id, PeriodComparator::fromRequest(['from' => '2026-10-01', 'to' => '2026-10-31']));

    return $postings->filter(fn (array $row): bool => $blocks->blockOf($row['posting'], $tracked) === $block)->values();
}

test('each part of a split is listed under its own block, not under its sibling\'s', function () {
    $seeded = seedSplitCashflowMonth();
    $rentPart = $seeded['rent_and_shopping.rent']->id;
    $shoppingPart = $seeded['rent_and_shopping.shopping']->id;

    expect(idsListedInBlock(CashflowBlock::Fixed))->toContain($rentPart)->not->toContain($shoppingPart)
        ->and(idsListedInBlock(CashflowBlock::General))->toContain($shoppingPart)->not->toContain($rentPart)
        ->and(idsListedInBlock(CashflowBlock::Variable))->not->toContain($rentPart)->not->toContain($shoppingPart);
});

test('each block lists every row that falls in it, each part on its own category and labels', function () {
    $seeded = seedSplitCashflowMonth();

    expect(idsListedInBlock(CashflowBlock::Fixed))->toBe(splitSeededIds($seeded, 'rent_and_shopping.rent', 'subscription_food_and_shopping.food', 'subscription_food_and_shopping.shopping', 'rent_and_food.rent', 'rent'))
        ->and(idsListedInBlock(CashflowBlock::Variable))->toBe(splitSeededIds($seeded, 'savings_and_food.food', 'holiday_salary_and_shopping.shopping', 'rent_and_food.food', 'food'))
        ->and(idsListedInBlock(CashflowBlock::General))->toBe(splitSeededIds($seeded, 'rent_and_shopping.shopping', 'investments_and_shopping.shopping', 'uncategorized_out', 'shopping_refund'))
        ->and(idsListedInBlock(CashflowBlock::Saved))->toBe(splitSeededIds($seeded, 'savings_and_food.savings'))
        ->and(idsListedInBlock(CashflowBlock::Invested))->toBe(splitSeededIds($seeded, 'investments_and_shopping.investments', 'to_investments'));
});

test('the SQL filter and the classifier agree on which rows fall in each block', function () {
    $seeded = seedSplitCashflowMonth();
    $postings = cashflowPostingsOf(collect($seeded)->pluck('id')->all());

    foreach (CashflowBlock::cases() as $block) {
        $classified = postingsInBlock($postings, $block)->pluck('posting.id')->unique()->sort()->values()->all();

        expect(idsListedInBlock($block))->toBe($classified, "block {$block->value}");
    }
});

test('the rows listed under a block add up to the block figure in the cashflow summary', function () {
    seedSplitCashflowMonth();

    $summary = $this->getJson('/api/cashflow/summary?'.http_build_query(['from' => '2026-10-01', 'to' => '2026-10-31']))
        ->assertOk()
        ->json('current');

    $figure = fn (CashflowBlock $block): int => -postingsInBlock(cashflowPostingsOf(idsListedInBlock($block)), $block)->sum('amount');

    expect($figure(CashflowBlock::Fixed))->toBe($summary['fixed_expense'])
        ->and($figure(CashflowBlock::Variable))->toBe($summary['variable_expense'])
        ->and($figure(CashflowBlock::General))->toBe($summary['general_expense'])
        ->and($figure(CashflowBlock::Saved))->toBe($summary['savings'])
        ->and($figure(CashflowBlock::Invested))->toBe($summary['investments'])
        ->and($summary['fixed_expense'])->toBe(60000 + 1500 + 500 + 1000 + 80000)
        ->and($summary['variable_expense'])->toBe(2000 + 3000 + 1000 + 5000)
        ->and($summary['general_expense'])->toBe(4000 + 1000 + 600 - 1000)
        ->and($summary['savings'])->toBe(10000)
        ->and($summary['investments'])->toBe(2000 + 7000);
});

test('the block query and the classifier agree on the parts of a single split', function () {
    $rent = splitBlockCategory(CategoryType::Expense);
    $food = splitBlockCategory(CategoryType::Expense);
    $shopping = splitBlockCategory(CategoryType::Expense);
    $savings = splitBlockCategory(CategoryType::Savings);
    splitBlockBudget(Budget::factory()->monthly()->fixed()->forCategories($rent)->create(['user_id' => $this->user->id]));
    splitBlockBudget(Budget::factory()->monthly()->forCategories($food)->create(['user_id' => $this->user->id]));

    $parts = collect(splitBlockParts([[$rent, -30000], [$shopping, -2000], [$savings, -5000]]));

    $blocks = app(CashflowBlockQuery::class);
    $period = PeriodComparator::fromRequest(['from' => '2026-10-01', 'to' => '2026-10-31']);
    $postings = cashflowPostingsOf($parts->pluck('id')->all());

    foreach (CashflowBlock::cases() as $block) {
        $listed = $blocks->apply(Transaction::query(), $block, $this->user->id, $period)->pluck('id')->sort()->values()->all();
        $classified = postingsInBlock($postings, $block)->pluck('posting.id')->sort()->values()->all();

        expect($listed)->toBe($classified, "block {$block->value}");
    }

    expect(postingsInBlock($postings, CashflowBlock::Fixed)->sum('amount'))->toBe(-30000)
        ->and(postingsInBlock($postings, CashflowBlock::General)->sum('amount'))->toBe(-2000)
        ->and(postingsInBlock($postings, CashflowBlock::Saved)->sum('amount'))->toBe(-5000)
        ->and(postingsInBlock($postings, CashflowBlock::Variable))->toBeEmpty();
});

test('the analysis of a block counts the parts listed under it', function () {
    seedSplitCashflowMonth();

    $analysis = $this->getJson('/api/transactions/analysis?'.http_build_query([
        'cashflow_block' => 'fixed',
        'date_from' => '2026-10-01',
        'date_to' => '2026-10-31',
    ]))->assertOk();

    expect($analysis->json('summary.expense'))->toBe(60000 + 1500 + 500 + 1000 + 80000)
        ->and($analysis->json('summary.count'))->toBe(5);
});

test('a select-all bulk edit over a block reaches the parts listed under it and nothing else', function () {
    $seeded = seedSplitCashflowMonth();
    $note = 'Reviewed fixed costs';
    $fixed = splitSeededIds($seeded, 'rent_and_shopping.rent', 'subscription_food_and_shopping.food', 'subscription_food_and_shopping.shopping', 'rent_and_food.rent', 'rent');

    $this->patchJson(route('transactions.bulk-update'), [
        'filters' => ['cashflow_block' => 'fixed', 'date_from' => '2026-10-01', 'date_to' => '2026-10-31'],
        'notes' => $note,
    ])->assertOk()->assertJsonPath('count', 5);

    expect(Transaction::query()->where('notes', $note)->pluck('id')->sort()->values()->all())
        ->toBe($fixed)
        ->toBe(idsListedInBlock(CashflowBlock::Fixed));
});

test('a select-all category change over a block recategorizes the parts listed under it and leaves the general rows alone', function () {
    $seeded = seedSplitCashflowMonth();
    $newCategory = splitBlockCategory(CategoryType::Expense);
    $food = $seeded['food']->category_id;
    $fixed = splitSeededIds($seeded, 'rent_and_shopping.rent', 'subscription_food_and_shopping.food', 'subscription_food_and_shopping.shopping', 'rent_and_food.rent', 'rent');

    $response = $this->patchJson(route('transactions.bulk-update'), [
        'filters' => ['cashflow_block' => 'fixed', 'date_from' => '2026-10-01', 'date_to' => '2026-10-31'],
        'category_id' => $newCategory->id,
    ])->assertOk();

    expect(collect($response->json('updated_ids'))->sort()->values()->all())->toBe($fixed)
        ->and($seeded['uncategorized_out']->fresh()->category_id)->toBeNull()
        ->and($seeded['food']->fresh()->category_id)->toBe($food)
        ->and($seeded['rent_and_shopping.shopping']->fresh()->category_id)->not->toBe($newCategory->id)
        ->and(Transaction::query()->where('category_id', $newCategory->id)->pluck('id')->sort()->values()->all())->toBe($fixed);
});

/**
 * October's summary figures, as the cashflow page reads them.
 *
 * @return array<string, int>
 */
function octoberCashflowSummary(): array
{
    return test()->getJson('/api/cashflow/summary?'.http_build_query(['from' => '2026-10-01', 'to' => '2026-10-31']))
        ->assertOk()
        ->json('current');
}

test('an uncategorized outflow carrying a fixed budget label is fixed on both faces, not general', function () {
    $streaming = Label::factory()->create(['user_id' => $this->user->id]);
    splitBlockBudget(Budget::factory()->monthly()->fixed()->forLabels($streaming)->create(['user_id' => $this->user->id]));
    $subscription = splitBlockTransaction(null, -1299, label: $streaming);

    $summary = octoberCashflowSummary();
    $postings = cashflowPostingsOf([$subscription->id]);

    expect(idsListedInBlock(CashflowBlock::Fixed))->toBe([$subscription->id])
        ->and(idsListedInBlock(CashflowBlock::General))->toBe([])
        ->and(postingsInBlock($postings, CashflowBlock::Fixed)->sum('amount'))->toBe(-1299)
        ->and(postingsInBlock($postings, CashflowBlock::General))->toBeEmpty()
        ->and($summary['fixed_expense'])->toBe(1299)
        ->and($summary['general_expense'])->toBe(0);
});

test('the parts of a split on an archived account after its archive date are in no block', function () {
    $rent = splitBlockCategory(CategoryType::Expense);
    $shopping = splitBlockCategory(CategoryType::Expense);
    splitBlockBudget(Budget::factory()->monthly()->fixed()->forCategories($rent)->create(['user_id' => $this->user->id]));
    $archived = Account::factory()->create(['user_id' => $this->user->id, 'currency_code' => 'EUR', 'type' => AccountType::Checking, 'archived_at' => '2026-10-05']);

    $partIds = collect(splitBlockParts([[$rent, -30000], [$shopping, -2000]], account: $archived))->pluck('id')->all();

    $summary = octoberCashflowSummary();

    expect(cashflowPostingsOf($partIds))->toBeEmpty()
        ->and($summary['expense'])->toBe(0)
        ->and($summary['fixed_expense'])->toBe(0)
        ->and($summary['general_expense'])->toBe(0);

    foreach (CashflowBlock::cases() as $block) {
        expect(array_intersect(idsListedInBlock($block), $partIds))->toBe([], "block {$block->value}");
    }
});

test('a split part is listed under its block only when it is dated in the period', function () {
    $rent = splitBlockCategory(CategoryType::Expense);
    $shopping = splitBlockCategory(CategoryType::Expense);
    splitBlockBudget(Budget::factory()->monthly()->fixed()->forCategories($rent)->create(['user_id' => $this->user->id]));

    $parts = [[$rent, -30000], [$shopping, -2000]];
    $inPeriod = splitBlockParts($parts);
    $lastDay = splitBlockParts($parts, date: '2026-10-31');
    splitBlockParts($parts, date: '2026-09-30');
    splitBlockParts($parts, date: '2026-11-01');

    $insideFixed = collect([$inPeriod[0]->id, $lastDay[0]->id])->sort()->values()->all();
    $insideGeneral = collect([$inPeriod[1]->id, $lastDay[1]->id])->sort()->values()->all();
    $blocks = app(CashflowBlockQuery::class);
    $period = PeriodComparator::fromRequest(['from' => '2026-10-01', 'to' => '2026-10-31']);
    $applied = fn (CashflowBlock $block): array => $blocks->apply(Transaction::query(), $block, $this->user->id, $period)
        ->pluck('id')->sort()->values()->all();

    expect(idsListedInBlock(CashflowBlock::Fixed))->toBe($insideFixed)
        ->and(idsListedInBlock(CashflowBlock::General))->toBe($insideGeneral)
        ->and(idsListedInBlock(CashflowBlock::Variable))->toBe([])
        ->and($applied(CashflowBlock::Fixed))->toBe($insideFixed)
        ->and($applied(CashflowBlock::General))->toBe($insideGeneral)
        ->and($applied(CashflowBlock::Variable))->toBe([]);
});
