<?php

namespace App\Http\Controllers\Forecast;

use App\Enums\RecurringChargeKindSource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Forecast\UpdateRecurringChargeKindRequest;
use App\Models\ForecastRecurringKind;
use Illuminate\Http\RedirectResponse;

/**
 * Moving a recurring charge to Subscriptions or Fixed, by hand. The choice
 * stands until the user moves it again (sync adaptation: upstream's AI
 * classification is not taken, so the user is the only one who sets it).
 */
class ForecastRecurringKindController extends Controller
{
    public function update(UpdateRecurringChargeKindRequest $request): RedirectResponse
    {
        ForecastRecurringKind::query()->updateOrCreate(
            [
                'user_id' => $request->user()->id,
                'space_id' => $request->user()->activeSpace()->id,
                'charge_key' => $request->charge()->key,
            ],
            ['kind' => $request->kind(), 'source' => RecurringChargeKindSource::User],
        );

        return back();
    }
}
