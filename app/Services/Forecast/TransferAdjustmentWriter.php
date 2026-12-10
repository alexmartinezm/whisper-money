<?php

namespace App\Services\Forecast;

use App\Models\Account;
use App\Models\ForecastTransferAdjustment;
use App\Models\User;
use App\Services\Forecast\Data\TransferEstimate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Stores what the user says about a usual transfer between their accounts
 * (see TransferAdjustments, which reads it), in the space they are in. A
 * figure and the accounts are kept apart, each over its own months, so
 * stopping a transfer for one month leaves where it goes alone. Setting the
 * same month again replaces what was set, and "from this month on" replaces
 * what started later too. This class is the fork's own.
 */
class TransferAdjustmentWriter
{
    public function __construct(
        private readonly TransferEstimator $estimator,
        private readonly ForecastAccounts $accounts,
    ) {}

    /**
     * The usual transfer the history has from one account to another, as
     * the forecast works it out now; null when it has none. It names the
     * pair an adjustment is kept under, so only a transfer between the
     * user's own accounts in the space can ever be adjusted.
     */
    public function learnt(User $user, string $fromAccountId, string $toAccountId): ?TransferEstimate
    {
        $spaceId = $user->activeSpace()->id;
        // Two months: the one in progress drops a transfer with nothing left to move, the next one never does.
        $estimates = $this->estimator->estimate($user, $spaceId, $this->accounts->included($user, $spaceId), $user->localToday()->toDateString(), 2);

        foreach ($estimates as $estimate) {
            if ($estimate->fromAccountId === $fromAccountId && $estimate->toAccountId === $toAccountId) {
                return $estimate;
            }
        }

        return null;
    }

    /**
     * The transfer's figure for a `Y-m` month, or from it on; zero stops it.
     */
    public function setAmount(User $user, TransferEstimate $transfer, string $month, bool $fromHere, int $amount): void
    {
        $startsOn = $month.'-01';

        $this->rows($user, $transfer, false)->whereDate('starts_on', $fromHere ? '>=' : '=', $startsOn)->delete();

        ForecastTransferAdjustment::query()->create([
            ...$this->bucket($user, $transfer),
            'starts_on' => $startsOn,
            'ends_on' => $fromHere ? null : ForecastCalendar::horizonEnd($startsOn, 1),
            'amount' => $amount,
        ]);
    }

    /**
     * The accounts the transfer moves between in a `Y-m` month: the ones
     * the user moved it to, else the pair it was learnt on.
     *
     * @return array{0: string, 1: string} From, to.
     */
    public function accountsIn(User $user, TransferEstimate $transfer, string $month): array
    {
        $moved = $this->rows($user, $transfer, true)
            ->orderByDesc('starts_on')
            ->orderByDesc('created_at')
            ->get()
            ->first(fn (ForecastTransferAdjustment $adjustment): bool => $adjustment->covers($month));

        return $moved === null ? [$transfer->fromAccountId, $transfer->toAccountId] : [(string) $moved->new_from_account_id, (string) $moved->new_to_account_id];
    }

    /**
     * Either side of the accounts the transfer moves between from a `Y-m`
     * month on; a side left null stays as it is in force that month. Run
     * it inside a transaction: it takes the transfer's edits one at a
     * time, so two of them sent at the same moment, one for each side,
     * both count, the second reading what the first wrote.
     *
     * @throws ValidationException When both sides end on the same account.
     */
    public function moveSides(User $user, TransferEstimate $transfer, string $month, ?string $fromAccountId, ?string $toAccountId): void
    {
        // The account the history has it leave is always there: its row is the lock every edit of the transfer waits on.
        Account::query()->whereKey($transfer->fromAccountId)->lockForUpdate()->get(['id']);

        [$from, $to] = $this->accountsIn($user, $transfer, $month);
        $from = $fromAccountId ?? $from;
        $to = $toAccountId ?? $to;

        if ($from === $to) {
            throw ValidationException::withMessages([
                $toAccountId === null ? 'new_from_account_id' : 'new_to_account_id' => __('Choose two different accounts.'),
            ]);
        }

        $this->moveTo($user, $transfer, $month, $from, $to);
    }

    /**
     * The accounts the transfer moves between from a `Y-m` month on. The
     * pair it was learnt on puts it back where the history has it.
     */
    public function moveTo(User $user, TransferEstimate $transfer, string $month, string $fromAccountId, string $toAccountId): void
    {
        $this->backToEstimate($user, $transfer, $month, true);

        if ([$fromAccountId, $toAccountId] === [$transfer->fromAccountId, $transfer->toAccountId]) {
            return;
        }

        ForecastTransferAdjustment::query()->create([
            ...$this->bucket($user, $transfer),
            'starts_on' => $month.'-01',
            'new_from_account_id' => $fromAccountId,
            'new_to_account_id' => $toAccountId,
        ]);
    }

    /**
     * From a `Y-m` month on the transfer is what the history says again:
     * what the user set from then on is deleted, and what they set earlier
     * ends the month before.
     *
     * @param  bool|null  $accounts  Only the accounts (`true`) or only the figure (`false`); null undoes both.
     */
    public function backToEstimate(User $user, TransferEstimate $transfer, string $month, ?bool $accounts = null): void
    {
        $startsOn = $month.'-01';

        $this->rows($user, $transfer, $accounts)->whereDate('starts_on', '>=', $startsOn)->delete();
        $this->rows($user, $transfer, $accounts)
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $startsOn))
            ->update(['ends_on' => ForecastCalendar::previousDay($startsOn)]);
    }

    /**
     * @return Builder<ForecastTransferAdjustment>
     */
    private function rows(User $user, TransferEstimate $transfer, ?bool $accounts): Builder
    {
        return ForecastTransferAdjustment::query()
            ->where($this->bucket($user, $transfer))
            ->when($accounts !== null, fn (Builder $query) => $query->changingAccounts($accounts));
    }

    /**
     * @return array{user_id: string, space_id: string, from_account_id: string, to_account_id: string}
     */
    private function bucket(User $user, TransferEstimate $transfer): array
    {
        return [
            'user_id' => $user->id,
            'space_id' => $user->activeSpace()->id,
            'from_account_id' => $transfer->fromAccountId,
            'to_account_id' => $transfer->toAccountId,
        ];
    }
}
