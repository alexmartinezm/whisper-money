<?php

use App\Enums\AccountType;
use App\Enums\CategoryType;
use App\Events\TransactionUpdated;
use App\Features\TransactionShare;
use App\Jobs\ReassignTransactionsToBudgets;
use App\Listeners\AssignTransactionToBudget;
use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\BudgetTransaction;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BudgetTransactionService;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Pennant\Feature;

/*
 * The fork's budget snapshots are recomputed by the assignment, under the row
 * lock of the transaction they weigh, never rescaled in SQL. A share edit only
 * clears the alerts of the periods it moves; the rewrite is the assignment
 * every write of a share already queues.
 */

beforeEach(function () {
    Http::fake();

    $this->user = User::factory()->onboarded()->create(['currency_code' => 'EUR']);
    $this->actingAs($this->user);
    $this->expense = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
});

function snapshotShareAccount(User $user, int $percentage): Account
{
    return Account::factory()->create([
        'user_id' => $user->id,
        'type' => AccountType::Checking,
        'currency_code' => 'EUR',
        'ownership_percentage' => $percentage,
    ]);
}

function snapshotSharePeriod(User $user, Category $category, array $budget = []): BudgetPeriod
{
    return BudgetPeriod::factory()->create([
        'budget_id' => Budget::factory()->forCategories($category)->create(['user_id' => $user->id, ...$budget])->id,
        'start_date' => now()->startOfMonth(),
        'end_date' => now()->endOfMonth(),
        'allocated_amount' => 100000,
    ]);
}

function snapshotShareRow(Account $account, ?Category $category, int $amount, int|float|null $share): Transaction
{
    return Transaction::factory()->create([
        'user_id' => $account->user_id,
        'account_id' => $account->id,
        'category_id' => $category?->id,
        'amount' => $amount,
        'currency_code' => 'EUR',
        'transaction_date' => now(),
        'ownership_percentage' => $share,
    ]);
}

/**
 * @return array<string, int> each budget period id the transaction is in, with its snapshot
 */
function snapshotsOf(Transaction $transaction): array
{
    return BudgetTransaction::query()
        ->where('transaction_id', $transaction->id)
        ->pluck('amount', 'budget_period_id')
        ->all();
}

function markLimitAlertsSent(BudgetPeriod ...$periods): void
{
    foreach ($periods as $period) {
        $period->update(['close_to_limit_notified' => true, 'over_limit_notified' => true]);
    }
}

function limitAlertsSent(BudgetPeriod $period): bool
{
    $period->refresh();

    return $period->close_to_limit_notified && $period->over_limit_notified;
}

describe('the share the assignment reads', function () {
    test('a stale copy handed to the assignment is snapshotted at the share of the row it locks', function () {
        $period = snapshotSharePeriod($this->user, $this->expense);
        $transaction = snapshotShareRow(snapshotShareAccount($this->user, 50), $this->expense, -80000, null);
        expect($period->spentAmount())->toBe(40000);

        $stale = Transaction::query()->with('account')->findOrFail($transaction->id);
        Transaction::query()->whereKey($transaction->id)->update(['ownership_percentage' => 25]);

        app(BudgetTransactionService::class)->assignTransactions([$stale], notify: false);

        expect($stale->ownership_percentage)->toBeNull()
            ->and($period->spentAmount())->toBe(20000);
    });

    test('the listener of a save reads the locked row too, not the copy its event carries', function () {
        $period = snapshotSharePeriod($this->user, $this->expense);
        $transaction = snapshotShareRow(snapshotShareAccount($this->user, 50), $this->expense, -80000, 25);
        $carried = Transaction::query()->findOrFail($transaction->id);

        Transaction::query()->whereKey($transaction->id)->update(['ownership_percentage' => 10]);
        app(AssignTransactionToBudget::class)->handle(new TransactionUpdated($carried));

        expect($carried->ownership_percentage)->toBe(25.0)
            ->and($period->spentAmount())->toBe(8000);
    });
});

describe('a single edit', function () {
    test('clears the alerts of its periods inside the edit and leaves the rewrite to the assignment it queues', function () {
        Feature::for($this->user)->activate(TransactionShare::class);
        $period = snapshotSharePeriod($this->user, $this->expense);
        $transaction = snapshotShareRow(snapshotShareAccount($this->user, 100), $this->expense, -80000, null);
        markLimitAlertsSent($period);
        Queue::fake();

        $this->patchJson(route('transactions.update', $transaction), ['ownership_percentage' => 50])->assertOk();

        // As production runs it: the alerts are cleared by the edit, the
        // snapshot still holds the old share until the queued assignment runs.
        expect(limitAlertsSent($period))->toBeFalse()
            ->and($period->spentAmount())->toBe(80000);
        Queue::assertPushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === AssignTransactionToBudget::class);
        Queue::assertNotPushed(ReassignTransactionsToBudgets::class);

        app(BudgetTransactionService::class)->assignTransaction($transaction->fresh(), notify: false);

        expect($period->spentAmount())->toBe(40000);
    });

    test('rolled back, a share edit clears no alert, so a retried edit runs it once more from the start', function () {
        $period = snapshotSharePeriod($this->user, $this->expense);
        $transaction = snapshotShareRow(snapshotShareAccount($this->user, 100), $this->expense, -80000, null);
        markLimitAlertsSent($period);

        try {
            DB::transaction(function () use ($transaction): void {
                $transaction->update(['ownership_percentage' => 50]);

                throw new RuntimeException('Deadlock found when trying to get lock');
            });
        } catch (RuntimeException) {
        }

        expect(limitAlertsSent($period))->toBeTrue()
            ->and($transaction->fresh()->ownership_percentage)->toBeNull()
            ->and($period->spentAmount())->toBe(80000);

        $transaction->refresh()->update(['ownership_percentage' => 50]);

        expect(limitAlertsSent($period))->toBeFalse()
            ->and($period->spentAmount())->toBe(40000);
    });

    test('a save that leaves the share as it is reads no budget table and keeps the alerts', function () {
        $period = snapshotSharePeriod($this->user, $this->expense);
        $transaction = snapshotShareRow(snapshotShareAccount($this->user, 100), $this->expense, -80000, 35.71);
        markLimitAlertsSent($period);
        Queue::fake();
        $transaction = $transaction->fresh();

        $notes = countQueries(fn () => $transaction->update(['notes' => 'Shared dinner']));
        $sameShare = countQueries(fn () => $transaction->update(['ownership_percentage' => 35.71]));

        $budgetQueries = collect([...$notes['queries'], ...$sameShare['queries']])
            ->filter(fn (string $sql): bool => str_contains($sql, 'budget_'));

        expect($budgetQueries->all())->toBe([])
            ->and($sameShare['count'])->toBe(0)
            ->and(limitAlertsSent($period))->toBeTrue();
    });
});

describe('a bulk edit', function () {
    test('clears the alerts and queues one reassignment for the rows whose share changed, none for a share sent again as it is', function () {
        Feature::for($this->user)->activate(TransactionShare::class);
        $account = snapshotShareAccount($this->user, 100);
        $period = snapshotSharePeriod($this->user, $this->expense);
        $alreadyThirty = snapshotShareRow($account, $this->expense, -10000, 30);
        $inheriting = snapshotShareRow($account, $this->expense, -20000, null);
        markLimitAlertsSent($period);
        Queue::fake();

        $this->patchJson(route('transactions.bulk-update'), [
            'transaction_ids' => [$alreadyThirty->id, $inheriting->id],
            'ownership_percentage' => 30,
        ])->assertOk()->assertJsonPath('updated_ids', [$inheriting->id]);

        expect(limitAlertsSent($period))->toBeFalse();
        Queue::assertPushedTimes(ReassignTransactionsToBudgets::class, 1);
        Queue::assertPushed(ReassignTransactionsToBudgets::class, fn (ReassignTransactionsToBudgets $job): bool => $job->transactionIds === [$inheriting->id] && ! $job->notify);

        markLimitAlertsSent($period);

        $this->patchJson(route('transactions.bulk-update'), [
            'transaction_ids' => [$alreadyThirty->id, $inheriting->id],
            'ownership_percentage' => 30.0,
        ])->assertOk()->assertJsonPath('updated_count', 0);

        expect(limitAlertsSent($period))->toBeTrue();
        Queue::assertPushedTimes(ReassignTransactionsToBudgets::class, 1);
    });
});

describe('an account share change', function () {
    test('leaves the rows carrying their own share, and the alerts only they move, as they were', function () {
        $groceries = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
        $account = snapshotShareAccount($this->user, 50);
        $ownSharePeriod = snapshotSharePeriod($this->user, $this->expense);
        $inheritingPeriod = snapshotSharePeriod($this->user, $groceries);
        $ownShare = snapshotShareRow($account, $this->expense, -80000, 25);
        $inheriting = snapshotShareRow($account, $groceries, -80000, null);
        markLimitAlertsSent($ownSharePeriod, $inheritingPeriod);
        Queue::fake();

        $account->update(['ownership_percentage' => 100]);

        expect(limitAlertsSent($ownSharePeriod))->toBeTrue()
            ->and(limitAlertsSent($inheritingPeriod))->toBeFalse();
        Queue::assertPushed(ReassignTransactionsToBudgets::class, fn (ReassignTransactionsToBudgets $job): bool => $job->transactionIds === [$inheriting->id]);

        (new ReassignTransactionsToBudgets([$inheriting->id], notify: false))->handle(app(BudgetTransactionService::class));

        expect(snapshotsOf($ownShare))->toBe([$ownSharePeriod->id => 20000])
            ->and(snapshotsOf($inheriting))->toBe([$inheritingPeriod->id => 80000]);
    });
});

describe('a share of 0', function () {
    test('takes a tracked expense out of its budget, keeps the catch-all from claiming it and sends nothing', function () {
        Feature::for($this->user)->activate(TransactionShare::class);
        $untrackedCategory = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
        $notifying = ['notify_on_new_transaction' => true, 'notify_on_close_to_limit' => true, 'notify_on_over_limit' => true];
        $tracked = snapshotSharePeriod($this->user, $this->expense, $notifying);
        $catchAll = BudgetPeriod::factory()->create([
            'budget_id' => Budget::factory()->catchAll()->create(['user_id' => $this->user->id, ...$notifying])->id,
            'start_date' => now()->startOfMonth(),
            'end_date' => now()->endOfMonth(),
            'allocated_amount' => 100000,
        ]);
        $account = snapshotShareAccount($this->user, 100);
        $trackedRow = snapshotShareRow($account, $this->expense, -120000, null);
        $untrackedRow = snapshotShareRow($account, $untrackedCategory, -120000, null);
        expect(snapshotsOf($trackedRow))->toBe([$tracked->id => 120000])
            ->and(snapshotsOf($untrackedRow))->toBe([$catchAll->id => 120000]);
        Mail::fake();

        $this->patchJson(route('transactions.update', $trackedRow), ['ownership_percentage' => 0])->assertOk();
        $this->patchJson(route('transactions.update', $untrackedRow), ['ownership_percentage' => 0])->assertOk();

        expect(snapshotsOf($trackedRow))->toBe([])
            ->and(snapshotsOf($untrackedRow))->toBe([])
            ->and(BudgetTransaction::query()->count())->toBe(0);
        Mail::assertNothingOutgoing();

        app(BudgetTransactionService::class)->rebuildCatchAllPeriod($catchAll);

        expect(BudgetTransaction::query()->count())->toBe(0);
        Mail::assertNothingOutgoing();
    });
});
