<?php

namespace App\Services\Forecast;

use App\Models\ForecastItem;
use App\Models\ForecastMatch;
use App\Models\User;

/**
 * Which months of the forecast a user can change. Closed months never: they
 * are what really happened. The month in progress only for what is still
 * to come, so a line a transaction already paid stays as it was. Later
 * months fully, for every user: this fork has no free-plan state, so
 * nothing here depends on the plan. "Today" is the owner's.
 */
class ForecastEditWindow
{
    public function firstMonth(User $user): string
    {
        return ForecastCalendar::monthKey($user->localToday()->toDateString());
    }

    public function allowsMonth(User $user, string $month): bool
    {
        return $month >= $this->firstMonth($user);
    }

    /**
     * A new line, or one moved to another day, starts on or after today.
     */
    public function allowsNewDate(User $user, string $date): bool
    {
        return $date >= $user->localToday()->toDateString() && $this->allowsMonth($user, ForecastCalendar::monthKey($date));
    }

    /**
     * Whether one occurrence of a line can change: its month is open and no
     * transaction paid it yet.
     */
    public function allowsOccurrence(User $user, ForecastItem $item, string $occurrenceDate): bool
    {
        return $this->allowsMonth($user, ForecastCalendar::monthKey($occurrenceDate))
            && ! ForecastMatch::query()->where('forecast_item_id', $item->id)->whereDate('occurrence_date', $occurrenceDate)->exists();
    }
}
