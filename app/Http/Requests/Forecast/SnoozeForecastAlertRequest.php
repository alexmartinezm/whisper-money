<?php

namespace App\Http\Requests\Forecast;

use App\Http\Requests\Forecast\Concerns\ScopesForecastEdits;
use App\Models\ForecastAlert;
use Illuminate\Foundation\Http\FormRequest;

/**
 * "Remind me in March" on one of the user's forecast alerts in the space
 * they are in (sync adaptation): someone else's alert, or one of another of
 * the user's spaces, reads as missing rather than forbidden, so the answer
 * does not tell an id that exists from one that does not.
 */
class SnoozeForecastAlertRequest extends FormRequest
{
    use ScopesForecastEdits;

    public function authorize(): bool
    {
        $this->abortUnlessOwned($this->alert(), $this->alert()->space_id);

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    public function alert(): ForecastAlert
    {
        return $this->route('alert');
    }
}
