<?php

namespace App\Features;

use App\Models\User;

/**
 * Gates the cash-flow forecast ("Previsión"). It decides:
 *
 * - the shared Inertia prop `features.forecast`, which shows the forecast's
 *   entry in the sidebar and in the phone's More sheet;
 * - the `/forecast` routes, which answer 404 without it;
 * - when `features.fullImportSettings` is shared: on Settings pages for
 *   everyone, and on every page for a user with the flag, since the user
 *   menu lists the Settings pages there (`canSeeFullImportSettings()` still
 *   decides its value);
 * - the audience of `forecast:refresh` and of the forecast's listeners and
 *   jobs (`ForecastAudience`): nobody else is read or written.
 *
 * Off by default: it resolves to false and is only ever on through a stored
 * value. Turn it on per user by email (`php artisan feature:enable Forecast
 * <email>`). `feature:enable Forecast all` is not a no-op: it turns it on
 * for every user who already has a stored row, and every signed-in page load
 * stores a `false` row through the shared props, so it reaches nearly
 * everyone.
 *
 * Guests never see the forecast, so they read it as off without a lookup.
 *
 * @api
 */
class Forecast
{
    /**
     * Resolve the feature's initial value.
     */
    public function resolve(?User $user): bool
    {
        return false;
    }
}
