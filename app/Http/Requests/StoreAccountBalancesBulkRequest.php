<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RefusesCreditCardBalance;
use App\Rules\StorableDate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Many daily balances for one account in a single request, for an import that
 * carries a balance per day (a broker export can hold years of them).
 *
 * Refuses a credit card, which has no balance. A connected account is taken,
 * as the web single-balance endpoint takes it: the "Import balances" drawer is
 * offered on one to fill in its history. The broker import keeps connected
 * accounts out in the browser, not here: it never offers one for the
 * portfolio (portfolioAccountOptions), and writes no balances to a connected
 * cash account, nor to any account whose balance is not the app's.
 */
class StoreAccountBalancesBulkRequest extends FormRequest
{
    use RefusesCreditCardBalance;

    /** The most balances one request may carry. */
    private const int MAX_BALANCES = 5000;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'balances' => ['required', 'array', 'list', 'max:'.self::MAX_BALANCES],
            'balances.*.balance_date' => ['required', 'date', new StorableDate],
            'balances.*.balance' => ['required', 'integer'],
            'balances.*.invested_amount' => ['nullable', 'integer'],
        ];
    }

    /**
     * Name the field rather than its position, since the drawer prefixes the
     * row the message is about.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'balances.*.balance_date' => 'balance date',
            'balances.*.balance' => 'balance',
            'balances.*.invested_amount' => 'invested amount',
        ];
    }

    /**
     * A credit card's refusal is about the whole list, not one row.
     */
    protected function noBalanceErrorKey(): string
    {
        return 'balances';
    }
}
