<?php

namespace App\Http\Requests\Forecast;

use App\Services\Forecast\Data\RecurringCharge;
use App\Services\Forecast\RecurringCharges;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The recurring charges the panel showed as new when the user opened it, by
 * their keys (see RecurringCharge::$key). Sync adaptation: upstream stores
 * any key without looking it up; here the keys are looked up among the
 * charges the user pays in their active space, as RecurringCharges last
 * worked them out (the ones the panel showed, as RecurringChargeRequest
 * reads them), and a key of someone else's charge, of another space's or
 * of one nobody pays is dropped in silence. The response is the same
 * either way, so it never tells which keys name a charge, and nothing is
 * stored under a key that is not the user's.
 */
class MarkRecurringChargesSeenRequest extends FormRequest
{
    /** More keys than any space has charges: a bound on what one request writes. */
    private const MAX_KEYS = 500;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'keys' => ['required', 'array', 'list', 'max:'.self::MAX_KEYS],
            'keys.*' => ['required', 'string', 'size:40', 'distinct'],
        ];
    }

    /**
     * The keys sent that name one of the user's charges in their active
     * space, in the order they came.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        $own = array_map(
            fn (RecurringCharge $charge): string => $charge->key,
            app(RecurringCharges::class)->for($this->user(), $this->user()->activeSpace()->id),
        );

        return array_values(array_intersect($this->validated('keys'), $own));
    }
}
