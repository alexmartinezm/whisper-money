<?php

namespace App\Services\Forecast;

use App\Models\Account;
use App\Models\ForecastRecurringKind;
use App\Models\ForecastRecurringView;
use App\Models\User;
use App\Services\Forecast\Data\RecurringCharge;

/**
 * The Transactions page's "Recurring charges" panel of one space: each
 * recurring charge (see RecurringCharges) with its account, and what they
 * all cost a month and a year, per currency. The transactions each charge
 * was detected from mark its rows, and `unreviewedCount` is what its header
 * button counts: the charges not classified yet or new to the user, each
 * once. A charge is new (`isNew`) until the user opens the panel with it in
 * it (see ForecastRecurringViewController).
 *
 * A charge's `kind` (`subscription` or `fixed`) is the one the user moved it
 * to (see ForecastRecurringKindController), and `kindSource` says who set it;
 * both are null for a charge nobody classified yet. Sync adaptation: the fork
 * does not take upstream's AI classification, so nothing here writes the
 * `ai` source, and nothing is sent anywhere to classify a charge.
 * The charges can be up to three days old (see RecurringCharges), so the
 * ones of an account deleted since are left out.
 *
 * An account name still encrypted on the owner's device goes out empty, and
 * so does a charge name read from encrypted descriptions alone: the client
 * labels both (sync adaptation: Account::readableName(), never ciphertext).
 */
class RecurringChargesPresenter
{
    public function __construct(private readonly RecurringCharges $charges) {}

    /**
     * `today` is the owner's day now, which the Transactions page's panel
     * tells a late charge by (sync adaptation: never the browser's clock).
     * The charges are the kept ones (see RecurringCharges), so they may have
     * been worked out up to three days before it: asking with the owner's
     * day would work them out again on every visit.
     *
     * @return array{charges: list<array<string, mixed>>, totals: list<array{currencyCode: string, monthly: int, yearly: int}>, unreviewedCount: int, today: string}
     */
    public function present(User $user, string $spaceId): array
    {
        $all = $this->charges->for($user, $spaceId);
        $accounts = Account::query()->whereKey(array_unique(array_map(fn (RecurringCharge $charge): string => $charge->accountId, $all)))->get(['id', 'name', 'name_iv'])
            ->mapWithKeys(fn (Account $account): array => [$account->id => $account->readableName()]);
        $charges = array_values(array_filter($all, fn (RecurringCharge $charge): bool => $accounts->has($charge->accountId)));
        $kinds = ForecastRecurringKind::query()->where('user_id', $user->id)->forSpace($spaceId)->get()->keyBy('charge_key');
        $seen = $this->seenKeys($user, $spaceId, $charges);
        $presented = array_map(fn (RecurringCharge $charge): array => $this->chargeOf($charge, $accounts->get($charge->accountId), $kinds->get($charge->key), ! isset($seen[$charge->key])), $charges);

        return [
            'charges' => $presented,
            'totals' => $this->totals($charges),
            'unreviewedCount' => count(array_filter($presented, fn (array $charge): bool => $charge['kind'] === null || $charge['isNew'])),
            'today' => $user->localToday()->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function chargeOf(RecurringCharge $charge, ?string $accountName, ?ForecastRecurringKind $kind, bool $isNew): array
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
            'isNew' => $isNew,
        ];
    }

    /**
     * The keys of `$charges` the user has seen in the space, as array keys.
     *
     * @param  list<RecurringCharge>  $charges
     * @return array<string, int>
     */
    private function seenKeys(User $user, string $spaceId, array $charges): array
    {
        if ($charges === []) {
            return [];
        }

        return ForecastRecurringView::query()
            ->where('user_id', $user->id)
            ->forSpace($spaceId)
            ->whereIn('charge_key', array_map(fn (RecurringCharge $charge): string => $charge->key, $charges))
            ->pluck('charge_key')
            ->flip()
            ->all();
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
