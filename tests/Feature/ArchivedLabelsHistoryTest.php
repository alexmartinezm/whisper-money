<?php

use App\Enums\CategoryType;
use App\Mcp\Servers\WhisperMoneyServer;
use App\Mcp\Tools\SplitTransaction;
use App\Mcp\Tools\UpdateBudget;
use App\Mcp\Tools\UpdateLabel;
use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\Category;
use App\Models\Label;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BudgetTransactionService;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Server\Testing\TestResponse;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\withHeaders;

/*
 * The fork's side of archivable labels: an archived label keeps counting in
 * everything already built on it (budgets with their mutable tracking, the
 * cashflow split, spending by label, the bulk edit's add-on-top labels), and
 * is only refused where something would newly gain it.
 */

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 10, 15)->startOfDay());

    $this->user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $this->account = Account::factory()->create(['user_id' => $this->user->id, 'currency_code' => 'EUR']);
    $this->category = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
    $this->trip = Label::factory()->create(['user_id' => $this->user->id, 'name' => 'Trip']);
    $this->active = Label::factory()->create(['user_id' => $this->user->id, 'name' => 'Groceries']);
});

/**
 * A plain-text October expense in the test's category.
 *
 * @param  list<Label>  $labels
 */
function archivedHistoryExpense(int $amount, array $labels = [], string $date = '2026-10-10'): Transaction
{
    $transaction = Transaction::factory()->plaintext()->create([
        'user_id' => test()->user->id,
        'account_id' => test()->account->id,
        'category_id' => test()->category->id,
        'amount' => $amount,
        'currency_code' => 'EUR',
        'transaction_date' => $date,
    ]);

    if ($labels !== []) {
        $transaction->labels()->attach(collect($labels)->pluck('id')->all());
    }

    return $transaction;
}

/**
 * Archive the label the way the settings page does.
 */
function archivedHistoryArchive(Label $label): void
{
    actingAs(test()->user)
        ->patch(route('labels.archived.update', $label), ['archived' => true])
        ->assertSessionHasNoErrors();

    expect($label->fresh()->isArchived())->toBeTrue();
}

/**
 * @param  class-string  $tool
 * @param  array<string, mixed>  $arguments
 */
function archivedHistoryTool(string $tool, array $arguments): TestResponse
{
    $user = test()->user;
    $user->withAccessToken($user->createToken('mcp', ['mcp:read', 'mcp:write'])->accessToken);

    return WhisperMoneyServer::actingAs($user)->tool($tool, $arguments);
}

/**
 * @return array<string, string>
 */
function archivedHistoryApi(): array
{
    return apiV1Bearer(test()->user, ['api:read', 'api:write']);
}

function archivedHistoryLabelBudget(Label $label): Budget
{
    $budget = Budget::factory()->monthly()->forLabels($label)->create(['user_id' => test()->user->id]);
    BudgetPeriod::factory()->create([
        'budget_id' => $budget->id,
        'start_date' => '2026-10-01',
        'end_date' => '2026-10-31',
        'allocated_amount' => 50_000,
    ]);

    return $budget;
}

/**
 * @return list<string>
 */
function archivedHistoryTrackedLabels(Budget $budget): array
{
    return $budget->labels()->pluck('labels.id')->sort()->values()->all();
}

describe('budgets tracking an archived label', function () {
    it('keeps counting and assigning the label\'s transactions after it is archived', function () {
        $budget = archivedHistoryLabelBudget($this->trip);
        $period = $budget->periods()->firstOrFail();
        $assigner = app(BudgetTransactionService::class);

        $assigner->assignTransaction(archivedHistoryExpense(-3_000, [$this->trip])->fresh());
        expect($period->spentAmount())->toBe(3_000);

        archivedHistoryArchive($this->trip);

        // A row that carries the label (an imported one, say) is still assigned.
        $assigner->assignTransaction(archivedHistoryExpense(-2_000, [$this->trip])->fresh());
        expect($period->spentAmount())->toBe(5_000);

        // Rebuilding the period from history finds both again.
        $period->budgetTransactions()->delete();
        $assigner->assignHistoricalTransactionsToPeriod($period);

        expect($period->spentAmount())->toBe(5_000);
    });

    it('lets an update keep the archived label it tracks but not add another archived one, on the web', function () {
        $budget = archivedHistoryLabelBudget($this->trip);
        $otherArchived = Label::factory()->archived()->create(['user_id' => $this->user->id]);
        archivedHistoryArchive($this->trip);

        actingAs($this->user)
            ->patch(route('budgets.update', $budget), ['label_ids' => [$this->trip->id, $this->active->id]])
            ->assertSessionHasNoErrors();

        expect(archivedHistoryTrackedLabels($budget))
            ->toBe(collect([$this->trip->id, $this->active->id])->sort()->values()->all());

        actingAs($this->user)
            ->patch(route('budgets.update', $budget), ['label_ids' => [$this->trip->id, $otherArchived->id]])
            ->assertSessionHasErrors('label_ids');

        expect(archivedHistoryTrackedLabels($budget))
            ->toBe(collect([$this->trip->id, $this->active->id])->sort()->values()->all());
    });

    it('lets an update keep the archived label it tracks but not add another archived one, through the API', function () {
        $budget = archivedHistoryLabelBudget($this->trip);
        $otherArchived = Label::factory()->archived()->create(['user_id' => $this->user->id]);
        archivedHistoryArchive($this->trip);

        withHeaders(archivedHistoryApi())
            ->patchJson("/api/v1/budgets/{$budget->id}", ['name' => 'Trips', 'label_ids' => [$this->trip->id]])
            ->assertOk();

        withHeaders(archivedHistoryApi())
            ->patchJson("/api/v1/budgets/{$budget->id}", ['label_ids' => [$this->trip->id, $otherArchived->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['label_ids' => 'is archived']);

        expect(archivedHistoryTrackedLabels($budget))->toBe([$this->trip->id])
            ->and($budget->fresh()->name)->toBe('Trips');
    });

    it('lets an update keep the archived label it tracks but not add another archived one, through the MCP', function () {
        $budget = archivedHistoryLabelBudget($this->trip);
        $otherArchived = Label::factory()->archived()->create(['user_id' => $this->user->id]);
        archivedHistoryArchive($this->trip);

        archivedHistoryTool(UpdateBudget::class, [
            'budget_id' => $budget->id,
            'label_ids' => [$this->trip->id, $otherArchived->id],
        ])->assertHasErrors(['is archived']);

        archivedHistoryTool(UpdateBudget::class, [
            'budget_id' => $budget->id,
            'label_ids' => [$this->trip->id, $this->active->id],
        ])->assertOk();

        expect(archivedHistoryTrackedLabels($budget))
            ->toBe(collect([$this->trip->id, $this->active->id])->sort()->values()->all());
    });

    it('does not refuse an update that leaves the tracked labels alone', function () {
        $budget = archivedHistoryLabelBudget($this->trip);
        archivedHistoryArchive($this->trip);

        actingAs($this->user)
            ->patch(route('budgets.update', $budget), ['name' => 'Old trips', 'allocated_amount' => 60_000])
            ->assertSessionHasNoErrors();

        expect($budget->fresh()->name)->toBe('Old trips')
            ->and(archivedHistoryTrackedLabels($budget))->toBe([$this->trip->id]);
    });
});

describe('figures built on an archived label', function () {
    it('gives the same cashflow summary and fixed-variable split before and after the label is archived', function () {
        $budget = Budget::factory()->monthly()->fixed()->forLabels($this->trip)->create(['user_id' => $this->user->id]);
        BudgetPeriod::factory()->create(['budget_id' => $budget->id, 'start_date' => '2026-10-01', 'end_date' => '2026-10-31', 'allocated_amount' => 50_000]);
        archivedHistoryExpense(-6_000, [$this->trip]);
        archivedHistoryExpense(-2_000);

        $summary = fn (): array => actingAs($this->user)
            ->getJson('/api/cashflow/summary?from=2026-10-01&to=2026-10-31')
            ->assertOk()
            ->json('current');

        $before = $summary();
        archivedHistoryArchive($this->trip);

        expect($before['fixed_expense'])->toBe(6_000)
            ->and($summary())->toBe($before);
    });

    it('reports spending under an archived label through the API', function () {
        archivedHistoryExpense(-2_500, [$this->trip]);
        archivedHistoryArchive($this->trip);

        withHeaders(archivedHistoryApi())
            ->getJson('/api/v1/analytics/spending-by-label?from=2026-10-01&to=2026-10-31')
            ->assertOk()
            ->assertJsonPath('data.labels.0.label_id', $this->trip->id)
            ->assertJsonPath('data.labels.0.amount', 2_500);
    });
});

describe('the bulk edit, which adds labels on top of each row\'s', function () {
    it('still takes every label off rows carrying an archived one', function () {
        $first = archivedHistoryExpense(-1_000, [$this->trip, $this->active]);
        $second = archivedHistoryExpense(-1_000, [$this->trip]);
        archivedHistoryArchive($this->trip);

        actingAs($this->user)->patchJson(route('transactions.bulk-update'), [
            'transaction_ids' => [$first->id, $second->id],
            'remove_all_labels' => true,
        ])->assertOk();

        expect($first->fresh()->labels)->toBeEmpty()
            ->and($second->fresh()->labels)->toBeEmpty();
    });

    it('checks every row of a select-all with no filter set', function () {
        archivedHistoryExpense(-1_000, [$this->trip]);
        $without = archivedHistoryExpense(-1_000);
        archivedHistoryArchive($this->trip);

        actingAs($this->user)->patchJson(route('transactions.bulk-update'), [
            'filters' => [],
            'label_ids' => [$this->trip->id],
        ])->assertUnprocessable()->assertJsonValidationErrors(['label_ids.0' => 'is archived']);

        expect($without->fresh()->labels)->toBeEmpty();
    });

    it('refuses an edit naming neither rows nor filters without reading the user\'s rows for its archived label', function () {
        $without = archivedHistoryExpense(-1_000);
        archivedHistoryArchive($this->trip);
        DB::enableQueryLog();

        actingAs($this->user)->patchJson(route('transactions.bulk-update'), [
            'label_ids' => [$this->trip->id],
        ])->assertUnprocessable()->assertJsonValidationErrors(['transaction_ids' => 'must name its transactions or its filters']);

        $selectionQueries = collect(DB::getQueryLog())->pluck('query')->filter(
            fn (string $query): bool => str_contains($query, 'label_transaction') || preg_match('/count\(\*\) as [`"]?aggregate[`"]? from [`"]?transactions/i', $query) === 1,
        );

        expect($selectionQueries->all())->toBe([])
            ->and($without->fresh()->labels)->toBeEmpty();
    });

    it('accepts an archived label when every filtered row already carries it, and adds the rest', function () {
        $first = archivedHistoryExpense(-1_000, [$this->trip]);
        $second = archivedHistoryExpense(-1_000, [$this->trip]);
        $untouched = archivedHistoryExpense(-1_000);
        archivedHistoryArchive($this->trip);

        actingAs($this->user)->patchJson(route('transactions.bulk-update'), [
            'filters' => ['label_ids' => [$this->trip->id]],
            'label_ids' => [$this->trip->id, $this->active->id],
        ])->assertOk()->assertJsonPath('count', 2);

        expect($first->fresh()->labels)->toHaveCount(2)
            ->and($second->fresh()->labels)->toHaveCount(2)
            ->and($untouched->fresh()->labels)->toBeEmpty();
    });
});

describe('splitting a transaction', function () {
    it('lets a part carry the original\'s archived label but not another one, through the API', function () {
        $original = archivedHistoryExpense(-3_000, [$this->trip]);
        $otherArchived = Label::factory()->archived()->create(['user_id' => $this->user->id]);
        archivedHistoryArchive($this->trip);

        withHeaders(archivedHistoryApi())->postJson("/api/v1/transactions/{$original->id}/split", [
            'splits' => [
                ['amount' => -1_000, 'label_ids' => [$this->trip->id]],
                ['amount' => -2_000, 'label_ids' => [$otherArchived->id]],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['splits.1.label_ids' => 'is archived']);

        withHeaders(archivedHistoryApi())->postJson("/api/v1/transactions/{$original->id}/split", [
            'splits' => [
                ['amount' => -1_000, 'label_ids' => [$this->trip->id]],
                ['amount' => -2_000],
            ],
        ])->assertCreated();

        expect($original->splits()->with('labels')->get()->flatMap->labels->pluck('id')->all())->toBe([$this->trip->id]);
    });

    it('refuses another archived label on a part through the MCP even when the original carries one', function () {
        $original = archivedHistoryExpense(-3_000, [$this->trip]);
        $otherArchived = Label::factory()->archived()->create(['user_id' => $this->user->id]);
        archivedHistoryArchive($this->trip);

        archivedHistoryTool(SplitTransaction::class, [
            'transaction_id' => $original->id,
            'splits' => [
                ['amount' => -1_000, 'label_ids' => [$this->trip->id, $otherArchived->id]],
                ['amount' => -2_000],
            ],
        ])->assertHasErrors(['is archived']);

        expect($original->fresh()->splits)->toBeEmpty();
    });
});

describe('label names through the MCP', function () {
    it('points update_label at unarchiving when the new name is an archived label\'s', function () {
        archivedHistoryArchive($this->trip);

        archivedHistoryTool(UpdateLabel::class, ['label_id' => $this->active->id, 'name' => 'Trip'])
            ->assertHasErrors(['Unarchive it instead']);

        expect($this->active->fresh()->name)->toBe('Groceries');
    });
});
