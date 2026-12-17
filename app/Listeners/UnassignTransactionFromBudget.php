<?php

namespace App\Listeners;

use App\Events\TransactionDeleted;
use App\Models\Transaction;
use App\Services\BudgetTransactionService;
use Illuminate\Contracts\Queue\ShouldQueue;

class UnassignTransactionFromBudget implements ShouldQueue
{
    /**
     * The number of times the listener may be attempted.
     *
     * The delete can lose a MySQL deadlock to a concurrent budget assignment
     * (or a bulk delete) holding locks on the budget_transactions index. A
     * deadlock is transient and the delete is idempotent, so retrying is safe;
     * failing for good would leave the soft-deleted transaction counted in the
     * budget's spent amount.
     */
    public int $tries = 3;

    /**
     * The number of seconds to wait before each retry.
     *
     * @var list<int>
     */
    public array $backoff = [1, 5];

    public function __construct(protected BudgetTransactionService $budgetTransactionService) {}

    /**
     * A row that is live again by the time this runs keeps its budgets: a
     * split merged back quickly restores its original, and with more than one
     * worker the original's own unassignment, queued by the split, can run
     * after the merge has put it back.
     */
    public function handle(TransactionDeleted $event): void
    {
        $transaction = $event->transaction;

        if (! $transaction->user || Transaction::query()->whereKey($transaction->id)->exists()) {
            return;
        }

        $this->budgetTransactionService->unassignTransaction($transaction);
    }
}
