<?php

namespace App\Services\Forecast;

use App\Enums\ForecastFrequency;
use App\Models\ForecastItem;
use App\Services\Forecast\Data\ForecastPlan;
use App\Services\Forecast\Data\Occurrence;

/**
 * Why a month runs short: its two largest charges on the account that do not
 * come every week or month. They are what the user already knows is coming, which explains
 * the dip. The usual transfers between the user's accounts (TransferEstimator)
 * are monthly too, so they never are one. The forecast page's warning and the
 * dashboard's card both say them.
 */
class ForecastAlertCauses
{
    private const LIMIT = 2;

    /**
     * @param  string|null  $month  `Y-m`; null has no causes.
     * @return list<array{name: string, amount: int}> Amounts positive, in the account's minor units.
     */
    public function for(ForecastPlan $plan, string $accountId, ?string $month): array
    {
        if ($month === null) {
            return [];
        }

        $items = $plan->items->keyBy('id');

        return collect($plan->input->occurrences)
            ->filter(fn (Occurrence $occurrence): bool => $occurrence->accountId === $accountId
                && $occurrence->amount < 0
                && ForecastCalendar::monthKey($occurrence->date) === $month
                && ! in_array($items->get($occurrence->itemId)?->frequency, [null, ForecastFrequency::Weekly, ForecastFrequency::Monthly], true))
            ->sortBy('amount')
            ->take(self::LIMIT)
            ->map(fn (Occurrence $occurrence): array => ['name' => (string) $items->get($occurrence->itemId)?->name, 'amount' => -$occurrence->amount])
            ->values()
            ->all();
    }

    /**
     * The causes as a page shows them (sync adaptation). A line confirmed
     * from charges whose description is still encrypted on the device is
     * stored with no name, never the ciphertext; it reads with a label,
     * given here, on the request, in the reader's language, rather than
     * stored in the language of the hourly run.
     *
     * @param  list<array{name: string, amount: int}>  $causes
     * @return list<array{name: string, amount: int}>
     */
    public static function labelled(array $causes): array
    {
        return array_map(fn (array $cause): array => ['name' => ForecastItem::labelFor($cause['name']), 'amount' => $cause['amount']], $causes);
    }
}
