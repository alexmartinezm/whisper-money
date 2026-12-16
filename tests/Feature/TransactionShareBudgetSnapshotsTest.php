<?php

use App\Enums\AccountType;
use App\Enums\BudgetNotificationType;
use App\Enums\CategoryType;
use App\Events\TransactionUpdated;
use App\Features\TransactionShare;
use App\Jobs\ReassignTransactionsToBudgets;
use App\Listeners\AssignTransactionToBudget;
use App\Mail\BudgetNotificationEmail;
use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\BudgetTransaction;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BudgetTransactionService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Pennant\Feature;

/*
 * The fork's budget snapshots are recomputed by the assignment, under the row
 * lock of the transaction they weigh, never rescaled in SQL. A single save
 * leaves the alerts to that assignment, which re-evaluates its periods; a bulk
 * edit, whose reassignment sends no alert, clears them once it has committed.
 *
 * Where the order matters, the queue is faked and its work run by hand after
 * the request, as production runs it: the edit commits, then a worker picks up
 * what it queued. The test suite's sync queue would run it inside the edit.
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
 * @return array<string, bool>
 */
function snapshotShareLimitAlertsOn(): array
{
    return ['notify_on_close_to_limit' => true, 'notify_on_over_limit' => true];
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

function noLimitAlertSent(BudgetPeriod $period): bool
{
    $period->refresh();

    return ! $period->close_to_limit_notified && ! $period->over_limit_notified;
}

/**
 * Run the budget assignments queued so far, through the queue's serialization,
 * as a worker does once the request that queued them has committed. The fake
 * starts afresh first, so nothing runs twice and what they queue is kept.
 */
function runQueuedShareAssignments(): void
{
    $listeners = Queue::pushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === AssignTransactionToBudget::class);
    $reassignments = Queue::pushed(ReassignTransactionsToBudgets::class);

    Queue::fake();

    foreach ($listeners as $listener) {
        $listener = unserialize(serialize($listener));
        $listener->withFakeQueueInteractions();
        $listener->handle(app());
    }

    foreach ($reassignments as $reassignment) {
        unserialize(serialize($reassignment))->handle(app(BudgetTransactionService::class));
    }
}

/**
 * How deep in transactions, counted from where $callback started, each write
 * to `budget_periods` ran: 0 is outside any transaction $callback opened.
 *
 * @return array<int, int>
 */
function budgetPeriodWriteDepths(Closure $callback): array
{
    $baseline = DB::transactionLevel();
    $depths = [];
    $recording = true;

    DB::listen(function (QueryExecuted $query) use ($baseline, &$depths, &$recording): void {
        if ($recording && str_starts_with($query->sql, 'update `budget_periods`')) {
            $depths[] = DB::transactionLevel() - $baseline;
        }
    });

    $callback();
    $recording = false;

    return $depths;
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
    test('runs no budget query inside the edit and leaves the rewrite to the assignment it queues', function () {
        Feature::for($this->user)->activate(TransactionShare::class);
        $period = snapshotSharePeriod($this->user, $this->expense);
        $transaction = snapshotShareRow(snapshotShareAccount($this->user, 100), $this->expense, -80000, null);
        markLimitAlertsSent($period);
        Queue::fake();

        $edit = countQueries(fn () => $this->patchJson(route('transactions.update', $transaction), ['ownership_percentage' => 50])->assertOk());

        expect(collect($edit['queries'])->filter(fn (string $sql): bool => str_contains($sql, 'budget_'))->all())->toBe([])
            ->and(limitAlertsSent($period))->toBeTrue()
            ->and(snapshotsOf($transaction))->toBe([$period->id => 80000]);
        Queue::assertPushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === AssignTransactionToBudget::class);
        Queue::assertNotPushed(ReassignTransactionsToBudgets::class);

        runQueuedShareAssignments();

        expect(snapshotsOf($transaction))->toBe([$period->id => 40000]);
    });

    test('cutting the share of an expense whose period stays over its limit sends no second alert', function () {
        Feature::for($this->user)->activate(TransactionShare::class);
        $period = snapshotSharePeriod($this->user, $this->expense, snapshotShareLimitAlertsOn());
        $transaction = snapshotShareRow(snapshotShareAccount($this->user, 100), $this->expense, -240000, null);
        expect(limitAlertsSent($period))->toBeTrue();
        Mail::fake();
        Queue::fake();

        $this->patchJson(route('transactions.update', $transaction), ['ownership_percentage' => 50])->assertOk();
        runQueuedShareAssignments();

        expect(snapshotsOf($transaction))->toBe([$period->id => 120000])
            ->and($period->limitStatus())->toBe('over_limit')
            ->and(limitAlertsSent($period))->toBeTrue();
        Mail::assertNothingOutgoing();
    });

    test('cutting the share below both thresholds lets the next crossing alert, once', function () {
        Feature::for($this->user)->activate(TransactionShare::class);
        $period = snapshotSharePeriod($this->user, $this->expense, snapshotShareLimitAlertsOn());
        $account = snapshotShareAccount($this->user, 100);
        $transaction = snapshotShareRow($account, $this->expense, -120000, null);
        expect(limitAlertsSent($period))->toBeTrue();
        Mail::fake();
        Queue::fake();

        $this->patchJson(route('transactions.update', $transaction), ['ownership_percentage' => 50])->assertOk();
        runQueuedShareAssignments();

        expect(snapshotsOf($transaction))->toBe([$period->id => 60000])
            ->and(noLimitAlertSent($period))->toBeTrue();
        Mail::assertNothingOutgoing();

        snapshotShareRow($account, $this->expense, -50000, null);
        runQueuedShareAssignments();

        expect($period->spentAmount())->toBe(110000);
        Mail::assertQueuedCount(1);
        Mail::assertQueued(BudgetNotificationEmail::class, fn (BudgetNotificationEmail $mail): bool => $mail->type === BudgetNotificationType::OverLimit);
    });

    test('raising the share over the limit sends one over-limit alert', function () {
        Feature::for($this->user)->activate(TransactionShare::class);
        $period = snapshotSharePeriod($this->user, $this->expense, snapshotShareLimitAlertsOn());
        $transaction = snapshotShareRow(snapshotShareAccount($this->user, 100), $this->expense, -150000, 50);
        expect(snapshotsOf($transaction))->toBe([$period->id => 75000])
            ->and(noLimitAlertSent($period))->toBeTrue();
        Mail::fake();
        Queue::fake();

        $this->patchJson(route('transactions.update', $transaction), ['ownership_percentage' => 100])->assertOk();
        runQueuedShareAssignments();

        expect(snapshotsOf($transaction))->toBe([$period->id => 150000])
            ->and(limitAlertsSent($period))->toBeTrue();
        Mail::assertQueuedCount(1);
        Mail::assertQueued(BudgetNotificationEmail::class, fn (BudgetNotificationEmail $mail): bool => $mail->type === BudgetNotificationType::OverLimit);
    });

    test('a save that sends the stored share again is no change: it runs no query and queues no assignment', function () {
        $period = snapshotSharePeriod($this->user, $this->expense);
        $transaction = snapshotShareRow(snapshotShareAccount($this->user, 100), $this->expense, -80000, 35.71);
        Queue::fake();
        $transaction = $transaction->fresh();

        $sameShare = countQueries(fn () => $transaction->update(['ownership_percentage' => 35.71]));

        expect($sameShare['count'])->toBe(0)
            ->and($transaction->wasChanged())->toBeFalse()
            ->and(snapshotsOf($transaction))->toBe([$period->id => 28568]);
        Queue::assertNothingPushed();
    });
});

describe('a bulk edit', function () {
    test('clears the alerts of the rows whose share changed only once it has committed, and queues one reassignment for them', function () {
        Feature::for($this->user)->activate(TransactionShare::class);
        $groceries = Category::factory()->create(['user_id' => $this->user->id, 'type' => CategoryType::Expense]);
        $account = snapshotShareAccount($this->user, 100);
        $changingPeriod = snapshotSharePeriod($this->user, $this->expense);
        $unchangedPeriod = snapshotSharePeriod($this->user, $groceries);
        $changing = snapshotShareRow($account, $this->expense, -20000, null);
        $alreadyThirty = snapshotShareRow($account, $groceries, -10000, 30);
        markLimitAlertsSent($changingPeriod, $unchangedPeriod);
        Queue::fake();

        $depths = budgetPeriodWriteDepths(fn () => $this->patchJson(route('transactions.bulk-update'), [
            'transaction_ids' => [$alreadyThirty->id, $changing->id],
            'ownership_percentage' => 30,
        ])->assertOk()->assertJsonPath('updated_ids', [$changing->id]));

        expect($depths)->toBe([0])
            ->and(limitAlertsSent($changingPeriod))->toBeFalse()
            ->and(limitAlertsSent($unchangedPeriod))->toBeTrue()
            ->and(snapshotsOf($changing))->toBe([$changingPeriod->id => 20000]);
        Queue::assertPushedTimes(ReassignTransactionsToBudgets::class, 1);
        Queue::assertPushed(ReassignTransactionsToBudgets::class, fn (ReassignTransactionsToBudgets $job): bool => $job->transactionIds === [$changing->id] && ! $job->notify);

        runQueuedShareAssignments();

        expect(snapshotsOf($changing))->toBe([$changingPeriod->id => 6000])
            ->and(snapshotsOf($alreadyThirty))->toBe([$unchangedPeriod->id => 3000]);
    });

    test('a share sent again as it is stored clears nothing and queues nothing', function () {
        Feature::for($this->user)->activate(TransactionShare::class);
        $account = snapshotShareAccount($this->user, 100);
        $period = snapshotSharePeriod($this->user, $this->expense);
        $first = snapshotShareRow($account, $this->expense, -10000, 30);
        $second = snapshotShareRow($account, $this->expense, -20000, 30);
        markLimitAlertsSent($period);
        Queue::fake();

        $depths = budgetPeriodWriteDepths(fn () => $this->patchJson(route('transactions.bulk-update'), [
            'transaction_ids' => [$first->id, $second->id],
            'ownership_percentage' => 30.0,
        ])->assertOk()->assertJsonPath('updated_count', 0));

        expect($depths)->toBe([])
            ->and(limitAlertsSent($period))->toBeTrue();
        Queue::assertNotPushed(ReassignTransactionsToBudgets::class);
    });

    test('one that fails inside its transaction clears nothing and queues nothing', function () {
        Feature::for($this->user)->activate(TransactionShare::class);
        $period = snapshotSharePeriod($this->user, $this->expense);
        $transaction = snapshotShareRow(snapshotShareAccount($this->user, 100), $this->expense, -20000, null);
        markLimitAlertsSent($period);
        Queue::fake();
        $failing = true;

        DB::listen(function (QueryExecuted $query) use (&$failing): void {
            if ($failing && str_starts_with($query->sql, 'update `transactions`')) {
                $failing = false;

                throw new RuntimeException('The bulk edit failed after writing the share.');
            }
        });

        $this->patchJson(route('transactions.bulk-update'), [
            'transaction_ids' => [$transaction->id],
            'ownership_percentage' => 30,
        ])->assertServerError();

        expect($failing)->toBeFalse()
            ->and($transaction->fresh()->ownership_percentage)->toBeNull()
            ->and(limitAlertsSent($period))->toBeTrue()
            ->and(snapshotsOf($transaction))->toBe([$period->id => 20000]);
        Queue::assertNotPushed(ReassignTransactionsToBudgets::class);
    });

    test('a share cut to 0 clears its period\'s alerts even when a worker reassigns the row the moment it is queued', function () {
        Feature::for($this->user)->activate(TransactionShare::class);
        $period = snapshotSharePeriod($this->user, $this->expense);
        $transaction = snapshotShareRow(snapshotShareAccount($this->user, 100), $this->expense, -20000, null);
        markLimitAlertsSent($period);
        $alertsSentWhenReassigned = null;

        Queue::before(function (JobProcessing $event) use ($period, &$alertsSentWhenReassigned): void {
            if ($event->job->resolveName() === ReassignTransactionsToBudgets::class) {
                $alertsSentWhenReassigned = limitAlertsSent($period);
            }
        });

        $this->patchJson(route('transactions.bulk-update'), [
            'transaction_ids' => [$transaction->id],
            'ownership_percentage' => 0,
        ])->assertOk();

        expect($alertsSentWhenReassigned)->toBeFalse()
            ->and(snapshotsOf($transaction))->toBe([])
            ->and(noLimitAlertSent($period))->toBeTrue();
    });

    test('a share cut to 0 clears its period\'s alerts when a worker reassigns the row after the request', function () {
        Feature::for($this->user)->activate(TransactionShare::class);
        $period = snapshotSharePeriod($this->user, $this->expense);
        $transaction = snapshotShareRow(snapshotShareAccount($this->user, 100), $this->expense, -20000, null);
        markLimitAlertsSent($period);
        Queue::fake();

        $this->patchJson(route('transactions.bulk-update'), [
            'transaction_ids' => [$transaction->id],
            'ownership_percentage' => 0,
        ])->assertOk();

        expect(noLimitAlertSent($period))->toBeTrue()
            ->and(snapshotsOf($transaction))->toBe([$period->id => 20000]);

        runQueuedShareAssignments();

        expect(snapshotsOf($transaction))->toBe([])
            ->and(noLimitAlertSent($period))->toBeTrue();
    });

    test('a clearing that fails is reported, and the edit still answers and queues its reassignment', function () {
        Feature::for($this->user)->activate(TransactionShare::class);
        $period = snapshotSharePeriod($this->user, $this->expense);
        $transaction = snapshotShareRow(snapshotShareAccount($this->user, 100), $this->expense, -20000, null);
        markLimitAlertsSent($period);
        Queue::fake();
        Exceptions::fake();

        $this->app->instance(BudgetTransactionService::class, new class extends BudgetTransactionService
        {
            public function forgetLimitAlertsOfTransactions(array $transactionIds): int
            {
                throw new RuntimeException('The limit alerts could not be cleared.');
            }
        });

        $this->patchJson(route('transactions.bulk-update'), [
            'transaction_ids' => [$transaction->id],
            'ownership_percentage' => 30,
        ])->assertOk()->assertJsonPath('updated_ids', [$transaction->id]);

        expect($transaction->fresh()->ownership_percentage)->toBe(30.0)
            ->and(limitAlertsSent($period))->toBeTrue();
        Queue::assertPushed(ReassignTransactionsToBudgets::class, fn (ReassignTransactionsToBudgets $job): bool => $job->transactionIds === [$transaction->id] && ! $job->notify);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'The limit alerts could not be cleared.');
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
        $notifying = ['notify_on_new_transaction' => true, ...snapshotShareLimitAlertsOn()];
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

        // Both periods went over their limits as the rows came in. Cleared
        // here, an assignment that still counted either row would alert again.
        $tracked->update(['close_to_limit_notified' => false, 'over_limit_notified' => false]);
        $catchAll->update(['close_to_limit_notified' => false, 'over_limit_notified' => false]);
        Mail::fake();
        Queue::fake();

        $this->patchJson(route('transactions.update', $trackedRow), ['ownership_percentage' => 0])->assertOk();
        $this->patchJson(route('transactions.update', $untrackedRow), ['ownership_percentage' => 0])->assertOk();
        runQueuedShareAssignments();

        expect(snapshotsOf($trackedRow))->toBe([])
            ->and(snapshotsOf($untrackedRow))->toBe([])
            ->and(BudgetTransaction::query()->count())->toBe(0);
        Mail::assertNothingOutgoing();

        app(BudgetTransactionService::class)->rebuildCatchAllPeriod($catchAll);

        expect(BudgetTransaction::query()->count())->toBe(0);
        Mail::assertNothingOutgoing();
    });
});
