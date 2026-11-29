<?php

namespace App\Services\Forecast;

use App\Models\Account;
use App\Models\ForecastRecurringKind;
use App\Models\User;
use App\Services\Forecast\Data\RecurringCharge;

/**
 * The Transactions page's "Recurring charges" panel of one space: each
 * recurring charge (see RecurringCharges) with its account, and what they
 * all cost a month and a year, per currency. The transactions each charge
 * was detected from mark its rows, and `unreviewedCount` (the charges not
 * classified yet) is what its header button counts.
 *
 * A charge's `kind` (`subscription` or `fixed`) is the one the user moved it
 * to (see ForecastRecurringKindController), and `kindSource` says who set it;
 * both are null for a charge nobody classified yet. Sync adaptation: the fork
 * does not take upstream's AI classification, so nothing here writes the
 * `ai` source, and nothing is sent anywhere to classify a charge.
 *
 * An account name still encrypted on the owner's device goes out empty, and
 * so does a charge name read from encrypted descriptions alone: the client
 * labels both (sync adaptation: Account::readableName(), never ciphertext).
 */
class RecurringChargesPresenter
{
    public function __construct(private readonly RecurringCharges $charges) {}

    /**
     * `today` is the owner's day the charges were detected on, which the
     * Transactions page's panel tells a late charge by (sync adaptation:
     * never the browser's clock).
     *
     * @return array{charges: list<array<string, mixed>>, totals: list<array{currencyCode: string, monthly: int, yearly: int}>, unreviewedCount: int, today: string}
     */
    public function present(User $user, string $spaceId): array
    {
        $today = $user->localToday()->toDateString();
        $charges = $this->charges->for($user, $spaceId, $today);
        $accounts = Account::query()->whereKey(array_unique(array_map(fn (RecurringCharge $charge): string => $charge->accountId, $charges)))->get(['id', 'name', 'name_iv'])
            ->mapWithKeys(fn (Account $account): array => [$account->id => $account->readableName()]);
        $kinds = ForecastRecurringKind::query()->where('user_id', $user->id)->forSpace($spaceId)->get()->keyBy('charge_key');
        $presented = array_map(fn (RecurringCharge $charge): array => $this->chargeOf($charge, $accounts->get($charge->accountId), $kinds->get($charge->key)), $charges);

        return [
            'charges' => $presented,
            'totals' => $this->totals($charges),
            'unreviewedCount' => count(array_filter($presented, fn (array $charge): bool => $charge['kind'] === null)),
            'today' => $today,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function chargeOf(RecurringCharge $charge, ?string $accountName, ?ForecastRecurringKind $kind): array
    {
        return [
            'key' => $charge->key,
            'name' => $charge->name,
            'accountId' => $charge->accountId,
            'accountName' => $accountName,
            'currencyCode' => $charge->currencyCode,
            'frequency' => $charge->frequency->value,
            'amount' => $charge->amount,
            'monthly' => $charge->monthly,
            'yearly' => $charge->yearly,
            'lastChargedOn' => $charge->lastChargedOn,
            'nextChargeOn' => $charge->nextChargeOn,
            'transactionIds' => $charge->transactionIds,
            'kind' => $kind?->kind?->value,
            'kindSource' => $kind?->source->value,
        ];
    }

    /**
     * What the charges cost a month and a year, per currency.
     *
     * @param  list<RecurringCharge>  $charges
     * @return list<array{currencyCode: string, monthly: int, yearly: int}>
     */
    private function totals(array $charges): array
    {
        $totals = [];

        foreach ($charges as $charge) {
            $totals[$charge->currencyCode] ??= ['currencyCode' => $charge->currencyCode, 'monthly' => 0, 'yearly' => 0];
            $totals[$charge->currencyCode]['monthly'] += $charge->monthly;
            $totals[$charge->currencyCode]['yearly'] += $charge->yearly;
        }

        return array_values($totals);
    }
}
