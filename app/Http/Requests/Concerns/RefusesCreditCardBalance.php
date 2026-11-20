<?php

namespace App\Http\Requests\Concerns;

use App\Models\Account;
use App\Services\Accounts\AccountBalanceRecorder;
use Illuminate\Contracts\Validation\Validator;

/**
 * For the requests that write balance rows on the route's account. A credit
 * card has a limit and what is in use of it instead of a balance, so a balance
 * written for one is refused rather than stored and hidden. A connected
 * account passes: these web surfaces let the user write its history.
 */
trait RefusesCreditCardBalance
{
    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $account = $this->route('account');

            // Someone else's account is the controller's 403 to give, so its
            // type is not revealed by a validation error first.
            if (! $account instanceof Account || $this->user()->cannot('update', $account)) {
                return;
            }

            foreach (AccountBalanceRecorder::noBalanceErrors($account, $this->noBalanceErrorKey()) as $key => $message) {
                $validator->errors()->add($key, $message);
            }
        }];
    }

    /**
     * The field the refusal is reported under. A request carrying many
     * balances overrides it with the name of its list.
     */
    protected function noBalanceErrorKey(): string
    {
        return 'balance';
    }
}
