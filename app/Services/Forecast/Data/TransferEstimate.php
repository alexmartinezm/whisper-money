<?php

namespace App\Services\Forecast\Data;

/**
 * What the user usually moves from one of their accounts to another in a
 * `Y-m` month, in positive minor units of both accounts' currency (a
 * transfer only pairs within one currency). In the month the projection
 * starts in, `amount` is what is left of it after what already moved
 * (`moved`); `planned` is the month's whole figure. It lands whole on
 * `date`.
 *
 * One of the two accounts may be one the forecast leaves out (a loan, a
 * house): the projector then moves only the side it projects, so the money
 * leaves or enters the forecast.
 *
 * Sync adaptation: a transfer that follows income leaves its account as
 * income lands in it: `incomeSharePpm` is the part of that income it moves
 * on, in millionths (null for every other transfer), `incomePending` what
 * it still has to move of income already received, and it moves on the
 * days of `landings` instead of whole on `date` (see
 * IncomeFollowingTransfers, which sets them).
 *
 * @api
 */
final readonly class TransferEstimate
{
    /**
     * @param  list<array{date: string, amount: int}>  $landings  What moves on each day, the earliest first.
     */
    public function __construct(
        public string $fromAccountId,
        public string $toAccountId,
        public string $fromAccountName,
        public string $toAccountName,
        public string $month,
        public int $amount,
        public int $planned,
        public int $moved,
        public string $date,
        public ?int $incomeSharePpm = null,
        public array $landings = [],
        public int $incomePending = 0,
    ) {}

    /**
     * The id its occurrences carry instead of a line's, the same in every
     * month, so the page shows the pair as one row.
     */
    public function key(): string
    {
        return 'transfer-estimate:'.$this->fromAccountId.':'.$this->toAccountId;
    }

    /**
     * The transfer as both engines work it out from the income, or null
     * when it does not follow income (sync adaptation).
     */
    public function following(): ?FollowingTransfer
    {
        return $this->incomeSharePpm === null ? null : new FollowingTransfer($this->key(), $this->fromAccountId, $this->toAccountId, $this->incomeSharePpm, $this->incomePending);
    }

    public function touches(string $accountId): bool
    {
        return $this->fromAccountId === $accountId || $this->toAccountId === $accountId;
    }

    /**
     * "Payroll → Daily". An account whose name is still encrypted on the
     * device reads with a label (sync adaptation).
     */
    public function label(): string
    {
        return self::accountLabel($this->fromAccountName).' → '.self::accountLabel($this->toAccountName);
    }

    private static function accountLabel(string $name): string
    {
        return $name !== '' ? $name : __('Encrypted account');
    }

    /**
     * The transfer as the projector moves it, or null when nothing is left
     * to move this month.
     */
    public function toOccurrence(): ?Occurrence
    {
        if ($this->amount <= 0) {
            return null;
        }

        return new Occurrence($this->key(), $this->fromAccountId, $this->toAccountId, $this->date, $this->date, -$this->amount, $this->incomeSharePpm !== null);
    }

    /**
     * The transfer as the projector moves it: one occurrence per landing,
     * or the whole of it on its usual day without any (sync adaptation).
     *
     * @return list<Occurrence>
     */
    public function toOccurrences(): array
    {
        if ($this->landings === []) {
            $occurrence = $this->toOccurrence();

            return $occurrence === null ? [] : [$occurrence];
        }

        return array_map(
            fn (array $landing): Occurrence => new Occurrence($this->key(), $this->fromAccountId, $this->toAccountId, $landing['date'], $landing['date'], -$landing['amount'], true),
            $this->landings,
        );
    }

    /**
     * The estimate moving only what its landings move, from the first of
     * them on (sync adaptation).
     *
     * @param  list<array{date: string, amount: int}>  $landings
     */
    public function landingOn(array $landings): self
    {
        $amount = array_sum(array_column($landings, 'amount'));

        return new self(
            $this->fromAccountId,
            $this->toAccountId,
            $this->fromAccountName,
            $this->toAccountName,
            $this->month,
            $amount,
            $this->moved + $amount,
            $this->moved,
            $landings[0]['date'] ?? $this->date,
            $this->incomeSharePpm,
            $landings,
            $this->incomePending,
        );
    }
}
