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
 * Sync adaptation: the user's own word on the month (see
 * TransferAdjustments). `adjusted` says they set its figure, stopped it
 * (`stopped`, nothing moves) or moved it to other accounts; the pair its
 * history is on, which their adjustments are kept under, is then
 * `learntFromAccountId` and `learntToAccountId` (null while it moves
 * between the accounts it was learnt on).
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
        public bool $adjusted = false,
        public bool $stopped = false,
        public ?string $learntFromAccountId = null,
        public ?string $learntToAccountId = null,
    ) {}

    /**
     * The id its occurrences carry instead of a line's, the same in every
     * month, so the page shows the pair as one row. A transfer the user
     * moved to other accounts also names the pair it was learnt on, so it
     * stays a row of its own next to what those accounts already move
     * (sync adaptation).
     */
    public function key(): string
    {
        $key = 'transfer-estimate:'.$this->fromAccountId.':'.$this->toAccountId;

        return $this->learntFromAccountId === null ? $key : $key.':'.$this->learntFromAccountId.':'.$this->learntToAccountId;
    }

    /**
     * The pair its history is on: the one the user's adjustments are kept
     * under (sync adaptation).
     *
     * @return array{0: string, 1: string} From, to.
     */
    public function learntPair(): array
    {
        return [$this->learntFromAccountId ?? $this->fromAccountId, $this->learntToAccountId ?? $this->toAccountId];
    }

    /**
     * Whether it leaves its account as income lands in it, a month the
     * user stopped included (sync adaptation).
     */
    public function followsIncome(): bool
    {
        return $this->incomeSharePpm !== null;
    }

    /**
     * The transfer as both engines work it out from the income, or null
     * when it does not follow income or the user stopped it this month
     * (sync adaptation).
     */
    public function following(): ?FollowingTransfer
    {
        return $this->incomeSharePpm === null || $this->stopped ? null : new FollowingTransfer($this->key(), $this->fromAccountId, $this->toAccountId, $this->incomeSharePpm, $this->incomePending);
    }

    /**
     * The estimate at the figure the user set for the month, of which only
     * what has not moved yet is left to move; zero stops it (sync
     * adaptation).
     */
    public function setTo(int $planned): self
    {
        return $this->with(['amount' => max($planned - $this->moved, 0), 'planned' => $planned, 'landings' => [], 'adjusted' => true, 'stopped' => $planned === 0]);
    }

    /**
     * The estimate moving between other accounts, with all it learnt: its
     * day, its figure, the share of the income it moves on (sync
     * adaptation).
     *
     * @param  array{0: string, 1: string}  $names  The accounts' names, from first.
     */
    public function movedTo(string $fromAccountId, string $toAccountId, array $names): self
    {
        [$learntFrom, $learntTo] = $this->learntPair();

        return $this->with([
            'fromAccountId' => $fromAccountId,
            'toAccountId' => $toAccountId,
            'fromAccountName' => $names[0],
            'toAccountName' => $names[1],
            'adjusted' => true,
            'learntFromAccountId' => $learntFrom,
            'learntToAccountId' => $learntTo,
        ]);
    }

    /**
     * The estimate with part of what it had left to move already moved:
     * what went between the accounts it was moved to before the forecast
     * knew (sync adaptation).
     */
    public function paid(int $alreadyMoved): self
    {
        return $alreadyMoved === 0 ? $this : $this->with(['amount' => max($this->amount - $alreadyMoved, 0), 'moved' => $this->moved + $alreadyMoved]);
    }

    /**
     * @param  array<string, mixed>  $changes  By property name.
     */
    private function with(array $changes): self
    {
        return new self(...[...get_object_vars($this), ...$changes]);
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

        return $this->with([
            'amount' => $amount,
            'planned' => $this->moved + $amount,
            'date' => $landings[0]['date'] ?? $this->date,
            'landings' => $landings,
        ]);
    }
}
