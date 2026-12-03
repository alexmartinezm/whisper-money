<?php

namespace App\Http\Controllers;

use App\Http\Requests\Forecast\SnoozeForecastAlertRequest;
use App\Models\ForecastAlert;
use App\Services\Forecast\ForecastDashboardAlert;
use Illuminate\Http\Response;

/**
 * "Remind me in March" on the dashboard's forecast warning: the card goes
 * away until the first day of the month before the problem one. Behind the
 * Forecast flag, like every forecast route.
 */
class ForecastAlertSnoozeController extends Controller
{
    public function store(SnoozeForecastAlertRequest $request, ForecastAlert $alert, ForecastDashboardAlert $dashboardAlert): Response
    {
        // The reminder would already be due: there is nothing to put off.
        abort_unless($dashboardAlert->snooze($alert, $request->user()), 422);

        return response()->noContent();
    }
}
