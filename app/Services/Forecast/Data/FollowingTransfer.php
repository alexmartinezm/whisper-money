<?php

namespace App\Services\Forecast\Data;

/**
 * A transfer that follows income (sync adaptation, see
 * IncomeFollowingTransfers): each day income lands in `accountId`,
 * `sharePpm` millionths of it move on to `destinationAccountId`. `pending`
 * is what it still has to move, on the day the projection starts, of income
 * that already landed. `itemId` is the id its occurrences carry, the
 * estimated transfer's.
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
    ) {}

    /**
     * @param  array{itemId: string, accountId: string, destinationAccountId: string, sharePpm: int, pending?: int}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data['itemId'], $data['accountId'], $data['destinationAccountId'], $data['sharePpm'], $data['pending'] ?? 0);
    }

    /**
     * @return array{itemId: string, accountId: string, destinationAccountId: string, sharePpm: int, pending: int}
     */
    public function toArray(): array
    {
        return [
            'itemId' => $this->itemId,
            'accountId' => $this->accountId,
            'destinationAccountId' => $this->destinationAccountId,
            'sharePpm' => $this->sharePpm,
            'pending' => $this->pending,
        ];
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
