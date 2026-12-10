<?php

namespace App\Http\Requests\Forecast;

use App\Http\Requests\Forecast\Concerns\ScopesForecastEdits;
use App\Services\Forecast\Data\TransferEstimate;
use App\Services\Forecast\TransferAdjustmentWriter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * One of the usual transfers between the user's accounts, by the pair of
 * accounts its history is on, from a month on. The pair is looked up among
 * the transfers the forecast works out for the user now, in the space they
 * are in, so another user's accounts, their own in another space, or a
 * pair they move nothing between, read as a transfer that does not exist.
 * On its own it is "back to the estimate": what the user set from that
 * month on goes.
 */
class ForecastTransferRequest extends FormRequest
{
    use ScopesForecastEdits;

    private ?TransferEstimate $transfer = null;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'from_account_id' => ['required', 'string'],
            'to_account_id' => ['required', 'string'],
            'month' => ['required', 'date_format:Y-m'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $this->transfer();

                if (! $this->editWindow()->allowsMonth($this->user(), $this->month())) {
                    $validator->errors()->add('month', __('This month can no longer be changed.'));
                }
            },
        ];
    }

    /**
     * The transfer as the history has it: a 404 when the user moves
     * nothing between the two accounts in the space.
     */
    public function transfer(): TransferEstimate
    {
        $this->transfer ??= app(TransferAdjustmentWriter::class)->learnt($this->user(), (string) $this->input('from_account_id'), (string) $this->input('to_account_id'));

        abort_if($this->transfer === null, 404);

        return $this->transfer;
    }

    public function month(): string
    {
        return (string) $this->input('month');
    }
}
