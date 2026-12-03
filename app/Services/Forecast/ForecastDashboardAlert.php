<?php

namespace App\Services\Forecast;

use App\Enums\ForecastAlertLevel;
use App\Models\ForecastAlert;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * The forecast warning the dashboard opens with: the soonest month an
 * account of the active space falls short in, from the stored alerts, so the
 * dashboard never projects the forecast. Only a strong alert that is open,
 * not snoozed, and in a month the forecast covers counts: the month in
 * progress and the twelve after it, for every user (sync adaptation: there
 * is no free-plan state).
 *
 * Only an account the forecast still includes counts (sync adaptation): one
 * left out of the forecast, or archived, keeps its open alerts until the next
 * refresh resolves them, and "See forecast" would open a page that is gone.
 *
 * Snoozing ("remind me in March") hides the card until the first day of the
 * month before the problem one. It covers the account's problem from that
 * month on, so the months after it, usually short for the same reason, do not
 * take the card's place the moment it is put away.
 */
class ForecastDashboardAlert
{
    public function __construct(private ForecastAccounts $accounts) {}

    /**
     * `today` is the owner's: the card names the year of a date outside it (sync adaptation).
     *
     * @return array{id: string, accountId: string, accountName: string, currencyCode: string, month: string, lowestBalance: int|null, lowestOn: string|null, causes: list<array{name: string, amount: int}>, remindOn: string|null, today: string}|null
     */
    public function for(User $user): ?array
    {
        $today = $user->localToday();
        $alert = $this->visible($user, $today)
            ->with('account:id,name,name_iv,currency_code')
            ->orderBy('month')
            ->orderBy('first_seen_at')
            ->first();

        if ($alert === null) {
            return null;
        }

        return [
            'id' => $alert->id,
            'accountId' => $alert->account_id,
            // Empty while it is encrypted on the device: the card labels it (sync adaptation).
            'accountName' => $alert->account->readableName(),
            'currencyCode' => $alert->account->currency_code,
            'month' => $alert->month->format('Y-m'),
            'lowestBalance' => $alert->lowest_balance,
            'lowestOn' => $alert->lowest_on?->toDateString(),
            'causes' => ForecastAlertCauses::labelled($alert->causes ?? []),
            'remindOn' => self::remindOn($alert, $today)?->toDateString(),
            'today' => $today->toDateString(),
        ];
    }

    /**
     * Put the alert's account away until the first day of the month before
     * the alert's, from the alert's month on.
     *
     * @return bool False when that day has already come: there is nothing to put off.
     */
    public function snooze(ForecastAlert $alert, User $user): bool
    {
        $remindOn = self::remindOn($alert, $user->localToday());

        if ($remindOn === null) {
            return false;
        }

        ForecastAlert::query()
            ->where('user_id', $user->id)
            ->where('account_id', $alert->account_id)
            ->whereNull('resolved_at')
            ->where('month', '>=', $alert->month->toDateString())
            ->where(fn (Builder $query) => $query->whereNull('snoozed_until')->orWhere('snoozed_until', '<', $remindOn->toDateString()))
            ->update(['snoozed_until' => $remindOn->toDateString()]);

        return true;
    }

    /**
     * Whether the card may show the alert at all, whatever its month or
     * account: a strong one, still open. Snoozing takes no other.
     */
    public static function mayShow(ForecastAlert $alert): bool
    {
        return $alert->level === ForecastAlertLevel::Strong && $alert->resolved_at === null;
    }

    /**
     * The first day of the month before the alert's, or null when that day
     * has already come: there is nothing to put off then.
     */
    private static function remindOn(ForecastAlert $alert, Carbon $today): ?Carbon
    {
        $remindOn = $alert->month->copy()->startOfMonth()->subMonthNoOverflow();

        return $remindOn->gt($today) ? $remindOn : null;
    }

    /**
     * @return Builder<ForecastAlert>
     */
    private function visible(User $user, Carbon $today): Builder
    {
        $firstMonth = $today->copy()->startOfMonth();
        $lastMonth = $firstMonth->copy()->addMonthsNoOverflow(ForecastAlertService::MONTHS - 1);
        $spaceId = $user->activeSpace()->id;

        return ForecastAlert::query()
            ->where('user_id', $user->id)
            ->forSpace($spaceId)
            ->where('level', ForecastAlertLevel::Strong)
            ->whereNull('resolved_at')
            ->whereBetween('month', [$firstMonth->toDateString(), $lastMonth->toDateString()])
            ->where(fn (Builder $query) => $query->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', $today->toDateString()))
            ->whereIn('account_id', $this->accounts->included($user, $spaceId)->modelKeys());
    }
}
