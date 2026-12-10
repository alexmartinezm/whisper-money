<?php

namespace App\Http\Controllers\Forecast;

use App\Http\Controllers\Controller;
use App\Http\Requests\Forecast\ForecastTransferRequest;
use App\Http\Requests\Forecast\StoreForecastTransferRequest;
use App\Services\Forecast\TransferAdjustmentWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/**
 * Adjusts one of the usual transfers between the user's accounts, which
 * the forecast learns from their history: stops it, sets its figure or
 * moves it to other accounts, for one month or from it on, and puts it
 * back to what the history says. It only changes the forecast. This
 * controller is the fork's own (see TransferAdjustments).
 */
class ForecastTransferController extends Controller
{
    public function store(StoreForecastTransferRequest $request, TransferAdjustmentWriter $writer): RedirectResponse
    {
        $transfer = $request->transfer();
        $amount = $request->amount();

        DB::transaction(function () use ($request, $writer, $transfer, $amount): void {
            // The side the request leaves alone is read here, under the writer's lock, not when it was validated.
            if ($request->changesAccounts()) {
                $writer->moveSides($request->user(), $transfer, $request->month(), $request->newFromAccountId(), $request->newToAccountId());
            }

            if ($request->backToEstimatedAmount()) {
                $writer->backToEstimate($request->user(), $transfer, $request->month(), false);
            } elseif ($amount !== null) {
                $writer->setAmount($request->user(), $transfer, $request->month(), $request->fromHere(), $amount);
            }
        });

        return back();
    }

    public function destroy(ForecastTransferRequest $request, TransferAdjustmentWriter $writer): RedirectResponse
    {
        DB::transaction(fn () => $writer->backToEstimate($request->user(), $request->transfer(), $request->month()));

        return back();
    }
}
