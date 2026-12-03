<?php

namespace App\Services\Forecast\Data;

use App\Enums\ForecastAlertLevel;

/**
 * A low-balance problem the evaluator found in one account's projected month.
 * A strong finding also carries what the dashboard's card says about it: the
 * lowest balance, the day it falls on and the charges behind it.
 */
final readonly class ForecastAlertFinding
{
    public function __construct(
        public string $accountId,
        public string $month,
        public ForecastAlertLevel $level,
        public ?int $lowestBalance = null,
        public ?string $lowestOn = null,
        /** @var list<array{name: string, amount: int}> */
        public array $causes = [],
    ) {}

    /**
     * The key a stored alert is found by: one per account and month.
     */
    public function key(): string
    {
        return self::keyFor($this->accountId, $this->month);
    }

    /**
     * @param  string  $month  `Y-m`.
     */
    public static function keyFor(string $accountId, string $month): string
    {
        return $accountId.'|'.$month;
    }
}
