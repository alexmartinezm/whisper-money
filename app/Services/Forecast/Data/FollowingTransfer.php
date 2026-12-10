<?php

namespace App\Services\Forecast\Data;

/**
 * A transfer that follows income (sync adaptation, see
 * IncomeFollowingTransfers): each day income lands in `accountId`,
 * `sharePpm` millionths of it move on to `destinationAccountId`. `pending`
 * is what it still has to move, on the day the projection starts, of income
 * that already landed. `itemId` is the id its occurrences carry, the
 * estimated transfer's. `fromMonth` and `untilMonth` (`Y-m`, both inclusive)
 * bound the months it moves in, for a transfer the user stopped or moved
 * to other accounts for some months only (see TransferAdjustments); null
 * leaves that end open.
 *
 * Both engines work the occurrences out from it, so an edit that changes
 * the income changes what follows it; toArray() is the shape
 * resources/js/lib/forecast/following.ts takes.
 */
final readonly class FollowingTransfer
{
    public function __construct(
        public string $itemId,
        public string $accountId,
        public string $destinationAccountId,
        private int $sharePpm,
        public int $pending = 0,
        private ?string $fromMonth = null,
        private ?string $untilMonth = null,
    ) {}

    /**
     * @param  array{itemId: string, accountId: string, destinationAccountId: string, sharePpm: int, pending?: int, fromMonth?: string|null, untilMonth?: string|null}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data['itemId'], $data['accountId'], $data['destinationAccountId'], $data['sharePpm'], $data['pending'] ?? 0, $data['fromMonth'] ?? null, $data['untilMonth'] ?? null);
    }

    /**
     * The months are only there when set, so a transfer the user never
     * touched keeps its shape.
     *
     * @return array{itemId: string, accountId: string, destinationAccountId: string, sharePpm: int, pending: int, fromMonth?: string, untilMonth?: string}
     */
    public function toArray(): array
    {
        return [
            'itemId' => $this->itemId,
            'accountId' => $this->accountId,
            'destinationAccountId' => $this->destinationAccountId,
            'sharePpm' => $this->sharePpm,
            'pending' => $this->pending,
            ...($this->fromMonth !== null ? ['fromMonth' => $this->fromMonth] : []),
            ...($this->untilMonth !== null ? ['untilMonth' => $this->untilMonth] : []),
        ];
    }

    /**
     * Whether it moves anything in a `Y-m` month.
     */
    public function movesIn(string $month): bool
    {
        return ($this->fromMonth === null || $month >= $this->fromMonth)
            && ($this->untilMonth === null || $month <= $this->untilMonth);
    }

    /**
     * Its share of an amount, in whole minor units. Split so that no
     * product passes 2^53, which keeps the TypeScript engine exact on the
     * largest amounts the forecast takes.
     */
    public function shareOf(int $amount): int
    {
        return self::share($amount, $this->sharePpm);
    }

    public static function share(int $amount, int $sharePpm): int
    {
        return intdiv($amount, 1_000_000) * $sharePpm + intdiv(($amount % 1_000_000) * $sharePpm, 1_000_000);
    }
}
