<?php

use App\Features\TransactionShare;
use App\Mcp\Servers\WhisperMoneyServer;
use App\Mcp\Tools\CreateTransaction;
use App\Mcp\Tools\SearchTransactions;
use App\Mcp\Tools\UpdateTransaction;
use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\BudgetTransaction;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionSplitter;
use Laravel\Pennant\Feature;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\withHeaders;

beforeEach(function () {
    fakeCurrencyApi();
    $this->user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $this->account = Account::factory()->create([
        'user_id' => $this->user->id,
        'currency_code' => 'EUR',
        'ownership_percentage' => 50,
    ]);
    $this->transaction = Transaction::factory()->plaintext()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => null,
        'amount' => -8_400,
        'currency_code' => 'EUR',
        'description' => 'Dinner out',
    ]);
});

describe('with the flag off', function () {
    beforeEach(function () {
        $category = Category::factory()->create(['user_id' => $this->user->id]);
        $budget = Budget::factory()->forCategories($category)->create(['user_id' => $this->user->id]);
        BudgetPeriod::factory()->create([
            'budget_id' => $budget->id,
            'start_date' => now()->subDays(30),
            'end_date' => now()->addDays(30),
        ]);
        // A share stored before the flag went off: an edit that wrote null
        // (or anything else) would move the snapshot off 30.00, the 35.71 %
        // of 84.00, since the assignment after every edit rewrites it.
        $this->transaction->update(['category_id' => $category->id, 'transaction_date' => now()->subDays(2), 'ownership_percentage' => 35.71]);

        expect(BudgetTransaction::query()->where('transaction_id', $this->transaction->id)->pluck('amount')->all())
            ->toBe([3_000]);
    });

    it('writes neither the row\'s share nor its budget snapshot on a single edit', function () {
        actingAs($this->user)->patchJson(route('transactions.update', $this->transaction), [
            'ownership_percentage' => 30,
            'notes' => 'Split with Ana',
        ])->assertOk()->assertJsonPath('data.ownership_percentage', 35.71);

        expect($this->transaction->fresh())
            ->ownership_percentage->toBe(35.71)
            ->notes->toBe('Split with Ana')
            ->and(BudgetTransaction::query()->where('transaction_id', $this->transaction->id)->pluck('amount')->all())
            ->toBe([3_000]);
    });

    it('writes neither the row\'s share nor its budget snapshot on a bulk edit that writes something else', function () {
        actingAs($this->user)->patchJson(route('transactions.bulk-update'), [
            'transaction_ids' => [$this->transaction->id],
            'ownership_percentage' => null,
            'notes' => 'Split with Ana',
        ])->assertOk()->assertJsonPath('updated_ids', [$this->transaction->id]);

        expect($this->transaction->fresh())
            ->ownership_percentage->toBe(35.71)
            ->notes->toBe('Split with Ana')
            ->and(BudgetTransaction::query()->where('transaction_id', $this->transaction->id)->pluck('amount')->all())
            ->toBe([3_000]);
    });
});

describe('the bulk edit\'s target', function () {
    it('refuses a share with neither ids nor filters instead of writing every row', function () {
        Feature::for($this->user)->activate(TransactionShare::class);
        $other = Transaction::factory()->create(['user_id' => $this->user->id, 'account_id' => $this->account->id]);

        actingAs($this->user)->patchJson(route('transactions.bulk-update'), [
            'ownership_percentage' => 10,
        ])->assertJsonValidationErrors('transaction_ids');

        expect($this->transaction->fresh()->ownership_percentage)->toBeNull()
            ->and($other->fresh()->ownership_percentage)->toBeNull();
    });
});

describe('rows the table re-renders', function () {
    it('carry the share that applies after a single edit', function () {
        Feature::for($this->user)->activate(TransactionShare::class);

        actingAs($this->user)->patchJson(route('transactions.update', $this->transaction), ['notes' => 'Dinner'])
            ->assertOk()
            ->assertJsonPath('data.effective_ownership_percentage', 50);

        actingAs($this->user)->patchJson(route('transactions.update', $this->transaction), ['ownership_percentage' => 30])
            ->assertOk()
            ->assertJsonPath('data.ownership_percentage', 30)
            ->assertJsonPath('data.effective_ownership_percentage', 30);
    });

    it('carry the share that applies after a bulk edit', function () {
        actingAs($this->user)->patchJson(route('transactions.bulk-update'), [
            'transaction_ids' => [$this->transaction->id],
            'notes' => 'Dinner',
        ])
            ->assertOk()
            ->assertJsonPath('transactions.0.id', $this->transaction->id)
            ->assertJsonPath('transactions.0.effective_ownership_percentage', 50);
    });
});

describe('the public API and MCP, with the flag on', function () {
    beforeEach(function () {
        Feature::for($this->user)->activate(TransactionShare::class);
        $this->apiWriter = apiV1Bearer($this->user, ['api:read', 'api:write']);
    });

    it('refuses the share on an API edit', function () {
        withHeaders($this->apiWriter)
            ->patchJson('/api/v1/transactions/'.$this->transaction->id, ['ownership_percentage' => 30, 'notes' => 'Dinner'])
            ->assertJsonValidationErrors('ownership_percentage');

        expect($this->transaction->fresh())
            ->ownership_percentage->toBeNull()
            ->notes->not->toBe('Dinner');
    });

    it('never writes the share through the API\'s label replacement or create', function () {
        withHeaders($this->apiWriter)
            ->putJson('/api/v1/transactions/'.$this->transaction->id.'/labels', ['label_ids' => [], 'ownership_percentage' => 30])
            ->assertJsonValidationErrors('ownership_percentage');

        withHeaders($this->apiWriter)->postJson('/api/v1/transactions', [
            'account_id' => $this->account->id,
            'description' => 'Cash',
            'amount' => -100,
            'transaction_date' => '2026-01-15',
            'ownership_percentage' => 30,
        ])->assertJsonValidationErrors('ownership_percentage');

        expect(Transaction::query()->whereNotNull('ownership_percentage')->exists())->toBeFalse();
    });

    it('ignores the share on an MCP edit and create', function () {
        $this->user->withAccessToken($this->user->createToken('mcp', ['mcp:read', 'mcp:write'])->accessToken);

        WhisperMoneyServer::actingAs($this->user)->tool(UpdateTransaction::class, [
            'transaction_id' => $this->transaction->id,
            'ownership_percentage' => 30,
            'notes' => 'Dinner',
        ])->assertOk();

        WhisperMoneyServer::actingAs($this->user)->tool(CreateTransaction::class, [
            'account_id' => $this->account->id,
            'description' => 'Cash',
            'amount' => -100,
            'transaction_date' => '2026-01-15',
            'ownership_percentage' => 30,
        ])->assertOk();

        expect($this->transaction->fresh()->notes)->toBe('Dinner')
            ->and(Transaction::query()->count())->toBe(2)
            ->and(Transaction::query()->whereNotNull('ownership_percentage')->exists())->toBeFalse();
    });

    it('shows neither the share nor the share that applies', function () {
        $this->transaction->update(['ownership_percentage' => 35.71]);
        $this->user->withAccessToken($this->user->createToken('mcp', ['mcp:read', 'mcp:write'])->accessToken);
        $hidden = ['ownership_percentage', 'effective_ownership_percentage'];

        $apiRow = withHeaders($this->apiWriter)
            ->getJson('/api/v1/transactions/'.$this->transaction->id)
            ->assertOk()
            ->json('data');
        $apiList = withHeaders($this->apiWriter)
            ->getJson('/api/v1/transactions')
            ->assertOk()
            ->json('data.0');
        $searched = mcpPayload(WhisperMoneyServer::actingAs($this->user)->tool(SearchTransactions::class, [])->assertOk())['transactions'][0];
        $updated = mcpPayload(WhisperMoneyServer::actingAs($this->user)->tool(UpdateTransaction::class, [
            'transaction_id' => $this->transaction->id,
            'notes' => 'Dinner',
        ])->assertOk())['transaction'];

        expect($apiRow['id'])->toBe($this->transaction->id)
            ->and($apiList['id'])->toBe($this->transaction->id)
            ->and($searched['id'])->toBe($this->transaction->id)
            ->and($updated['id'])->toBe($this->transaction->id);

        foreach ([$apiRow, $apiList, $searched, $updated] as $row) {
            expect(array_intersect($hidden, array_keys($row)))->toBe([]);
        }
    });
});

describe('a split', function () {
    beforeEach(function () {
        Feature::for($this->user)->activate(TransactionShare::class);
        $this->transaction->update(['ownership_percentage' => 35.71]);
        $this->parts = app(TransactionSplitter::class)->split($this->transaction, [['amount' => -5_000], ['amount' => -3_400]]);
    });

    it('gets the original\'s share back when it is merged', function () {
        app(TransactionSplitter::class)->merge($this->parts->first());

        expect($this->transaction->fresh())
            ->trashed()->toBeFalse()
            ->ownership_percentage->toBe(35.71);
    });

    it('leaves the siblings and the trashed original alone when one part\'s share changes', function () {
        [$edited, $sibling] = $this->parts->all();

        actingAs($this->user)->patchJson(route('transactions.update', $edited), ['ownership_percentage' => 100])->assertOk();

        expect($edited->fresh()->ownership_percentage)->toBe(100.0)
            ->and($sibling->fresh()->ownership_percentage)->toBe(35.71)
            ->and(Transaction::withTrashed()->find($this->transaction->id)->ownership_percentage)->toBe(35.71);
    });

    it('keeps the trashed original out of reach of the single and the bulk edit', function () {
        actingAs($this->user)->patchJson(route('transactions.update', $this->transaction), ['ownership_percentage' => 10])
            ->assertNotFound();

        actingAs($this->user)->patchJson(route('transactions.bulk-update'), [
            'transaction_ids' => [$this->transaction->id],
            'ownership_percentage' => 10,
        ])->assertForbidden();

        actingAs($this->user)->patchJson(route('transactions.bulk-update'), [
            'filters' => [],
            'ownership_percentage' => 10,
        ])->assertOk()->assertJsonPath('count', 2);

        expect(Transaction::withTrashed()->find($this->transaction->id)->ownership_percentage)->toBe(35.71)
            ->and($this->parts->map(fn (Transaction $part): ?float => $part->fresh()->ownership_percentage)->all())->toBe([10.0, 10.0]);
    });
});
