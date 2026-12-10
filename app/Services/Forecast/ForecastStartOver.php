<?php

namespace App\Services\Forecast;

use App\Models\Account;
use App\Models\ForecastAccountSetting;
use App\Models\ForecastAlert;
use App\Models\ForecastDismissal;
use App\Models\ForecastEstimateAdjustment;
use App\Models\ForecastExcludedTransaction;
use App\Models\ForecastItem;
use App\Models\ForecastItemOverride;
use App\Models\ForecastItemVersion;
use App\Models\ForecastMatch;
use App\Models\ForecastRecurringDrop;
use App\Models\ForecastReviewCompletion;
use App\Models\ForecastSnapshot;
use App\Models\ForecastTransferAdjustment;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * "Start over": forgets everything the user built in one space's forecast, so
 * it is worked out again from their transactions and the review opens as for
 * a new user. Only that user's rows in that space go, and they go for good
 * (lines are force-deleted, with their versions, overrides and matches):
 * another member of a shared space, or the user's other spaces, keep theirs.
 *
 * This fork has no bell for forecast alerts, so there is no notification
 * row to take away with them (sync adaptation). The charges the user is
 * dropping go by name, not only through their adjustment's cascade, so the
 * list stays the whole of what starting over deletes (sync adaptation).
 * What the user said about their usual transfers goes too (sync adaptation,
 * see TransferAdjustments).
 */
class ForecastStartOver
{
    public function __construct(
        private readonly ForecastSuggestionCount $count,
        private readonly RecurringCharges $recurringCharges,
    ) {}

    public function startOver(User $user, string $spaceId): void
    {
        DB::transaction(function () use ($user, $spaceId): void {
            $this->deleteLines($user, $spaceId);

            ForecastExcludedTransaction::query()
                ->whereIn('transaction_id', Transaction::withTrashed()->select('id')->where('user_id', $user->id)->where('space_id', $spaceId))
                ->delete();
            ForecastAccountSetting::query()
                ->whereIn('account_id', Account::withTrashed()->select('id')->where('user_id', $user->id)->where('space_id', $spaceId))
                ->delete();

            foreach ([ForecastRecurringDrop::class, ForecastEstimateAdjustment::class, ForecastTransferAdjustment::class, ForecastDismissal::class, ForecastSnapshot::class, ForecastAlert::class, ForecastReviewCompletion::class] as $model) {
                $model::query()->where('user_id', $user->id)->forSpace($spaceId)->delete();
            }
        });

        $this->count->forget($user, $spaceId);
        $this->recurringCharges->forget($user, $spaceId);
    }

    private function deleteLines(User $user, string $spaceId): void
    {
        $items = ForecastItem::withTrashed()->select('id')->where('user_id', $user->id)->forSpace($spaceId);

        foreach ([ForecastMatch::class, ForecastItemOverride::class, ForecastItemVersion::class] as $model) {
            $model::query()->whereIn('forecast_item_id', $items)->delete();
        }

        ForecastItem::withTrashed()->where('user_id', $user->id)->forSpace($spaceId)->forceDelete();
    }
}
