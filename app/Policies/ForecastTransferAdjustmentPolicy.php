<?php

namespace App\Policies;

use App\Models\ForecastTransferAdjustment;
use App\Policies\Concerns\HandlesForecastOwnership;
use Illuminate\Database\Eloquent\Model;

class ForecastTransferAdjustmentPolicy
{
    use HandlesForecastOwnership;

    protected function ownerId(Model $model): ?string
    {
        return $model instanceof ForecastTransferAdjustment ? $model->user_id : null;
    }
}
