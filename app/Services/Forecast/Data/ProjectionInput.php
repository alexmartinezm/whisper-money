<?php

namespace App\Services\Forecast\Data;

/**
 * Everything ForecastProjector works from. `startDate` is a `Y-m-d` day; the
 * projection covers its month and the `horizonMonths - 1` months after it.
 * `followingTransfers` (sync adaptation) are the transfers whose occurrences
 * the projector works out from the input's income, see
 * FollowingTransferOccurrences.
 *
 * The forecast pages, jobs and MCP tool of the later phases call it; until
 * then only the tests do.
 *
 * @api
 */
final readonly class ProjectionInput
{
    /**
     * @param  list<ProjectionAccount>  $accounts
     * @param  list<Occurrence>  $occurrences
     * @param  list<MonthlyEstimate>  $estimates
     * @param  list<FollowingTransfer>  $followingTransfers
     */
    public function __construct(
        public array $accounts,
        public array $occurrences,
        public array $estimates,
        public string $startDate,
        public int $horizonMonths,
        public array $followingTransfers = [],
    ) {}

    /**
     * @param  array{accounts: list<array{id: string, openingBalance: int, annualRateBps?: int|null, minimumBalance?: int|null, trendSlope?: int|null, trendBand?: int|null}>, occurrences: list<array{itemId: string, accountId: string, destinationAccountId?: string|null, date: string, occurrenceDate?: string, amount: int}>, estimates?: list<array{accountId: string, month: string, amount: int}>, startDate: string, horizonMonths: int, followingTransfers?: list<array{itemId: string, accountId: string, destinationAccountId: string, sharePpm: int, pending?: int, fromMonth?: string|null, untilMonth?: string|null}>}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            array_map(ProjectionAccount::fromArray(...), $data['accounts']),
            array_map(Occurrence::fromArray(...), $data['occurrences']),
            array_map(MonthlyEstimate::fromArray(...), $data['estimates'] ?? []),
            $data['startDate'],
            $data['horizonMonths'],
            array_map(FollowingTransfer::fromArray(...), $data['followingTransfers'] ?? []),
        );
    }
}
