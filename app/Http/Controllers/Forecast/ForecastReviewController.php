<?php

namespace App\Http\Controllers\Forecast;

use App\Http\Controllers\Controller;
use App\Http\Requests\Forecast\StoreForecastReviewRequest;
use App\Services\Forecast\ForecastReviewConfirmation;
use Illuminate\Http\RedirectResponse;

/**
 * The forecast's review, behind the Forecast flag: the user keeps the
 * suggested lines they want, dismisses the rest and adds their yearly
 * payments. Nothing depends on the plan: every user with the flag answers it
 * and sees what it stores.
 */
class ForecastReviewController extends Controller
{
    public function store(StoreForecastReviewRequest $request, ForecastReviewConfirmation $confirmation): RedirectResponse
    {
        $user = $request->user();

        $confirmation->confirm($user, $user->activeSpace()->id, $request->answers());

        return back();
    }
}
