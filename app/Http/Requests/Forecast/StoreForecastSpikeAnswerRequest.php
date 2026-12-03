<?php

namespace App\Http\Requests\Forecast;

use App\Enums\ForecastSpikeAnswer;
use App\Http\Requests\Forecast\Concerns\ScopesForecastEdits;
use App\Models\Transaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The answer to "¿Fue puntual o se repite?" about one of the user's
 * transactions in the space they are in, on an account the forecast
 * includes (sync adaptation): a charge of an archived account, or of one
 * left out of the forecast, would add a line or an exclusion the forecast
 * never shows, so it reads as missing.
 */
class StoreForecastSpikeAnswerRequest extends FormRequest
{
    use ScopesForecastEdits;

    public function authorize(): bool
    {
        $this->abortUnlessOwned($this->transaction(), $this->transaction()->space_id);
        abort_unless(in_array($this->transaction()->account_id, $this->includedAccountIds(), true), 404);

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'answer' => ['required', Rule::enum(ForecastSpikeAnswer::class)],
        ];
    }

    public function transaction(): Transaction
    {
        return $this->route('transaction');
    }

    public function answer(): ForecastSpikeAnswer
    {
        return ForecastSpikeAnswer::from((string) $this->input('answer'));
    }
}
