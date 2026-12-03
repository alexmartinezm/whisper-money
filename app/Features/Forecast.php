<?php

namespace App\Features;

use App\Models\User;

/**
 * Gates the cash-flow forecast ("Previsión"). For now it only gates the
 * forecast's background work (matching transactions to forecast occurrences,
 * the monthly snapshots and `forecast:refresh`); the forecast has no screen
 * yet. Off for everyone until activated per user (`php artisan
 * feature:enable Forecast <email>`): with it off, nothing in the app changes.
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
