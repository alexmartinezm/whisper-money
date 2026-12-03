<?php

namespace App\Http\Requests\Concerns;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\SavingsGoal;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The savings account a goal's auto-tag rule may watch.
 *
 * @mixin FormRequest
 */
trait ValidatesAutoTagAccount
{
    use ValidatesUserOwnedResources;

    /**
     * Only a savings account: on any other type an incoming transfer counts
     * against the goal, not towards it. One of $spaceId, where the goal's rule
     * and label live. And one no other running goal already watches: rules
     * stop at the first match, so a second goal on the same account would
     * never see a transfer.
     *
     * The checks stop at the first refusal: past one that says the account is
     * not the caller's, nothing else may be said about it. And the goal that
     * already watches an account is named to its owner only: in a shared
     * space it can be another member's, on their account or on the caller's.
     *
     * @param  SavingsGoal|null  $except  the goal being changed, which may keep its own account
     * @return list<mixed>
     */
    protected function autoTagAccountRules(string $spaceId, ?SavingsGoal $except = null): array
    {
        return [
            'bail',
            'nullable',
            'uuid',
            $this->userOwnedAccountOfType(AccountType::Savings)->where('space_id', $spaceId),
            function (string $attribute, mixed $value, Closure $fail) use ($except): void {
                $owner = is_string($value) ? SavingsGoal::autoTaggingAccount($value, $except) : null;

                if ($owner === null) {
                    return;
                }

                $fail($owner->isNameableTo($this->user())
                    ? __('This account already feeds “:goal”. Pick another one, or leave contributions to be linked by hand.', ['goal' => $owner->name])
                    : __('This account already feeds another goal. Pick another one, or leave contributions to be linked by hand.'));
            },
            // A rule reads the account's name in the clear: built from a name
            // still encrypted on the device it would store ciphertext and
            // never match.
            function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && Account::query()->whereKey($value)->whereNotNull('name_iv')->exists()) {
                    $fail(__('This account’s name is encrypted on your device, so a rule cannot match it. Pick another one, or leave contributions to be linked by hand.'));
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function autoTagAccountMessages(): array
    {
        return [
            'auto_tag_account_id.exists' => __('Pick one of your savings accounts.'),
        ];
    }
}
