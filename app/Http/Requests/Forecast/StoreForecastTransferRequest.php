<?php

namespace App\Http\Requests\Forecast;

use App\Models\Account;
use App\Services\Forecast\TransferAdjustmentWriter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What the user says about one of their usual transfers, for one month or
 * from it on: its figure (zero stops it; `estimate` puts back the one the
 * history gives, from the month on), the accounts it moves between instead
 * (always from the month on; either side on its own, the other staying as
 * it is in force), or both. A transfer that follows income takes no figure,
 * since its amount is a share of each income, and keeps the account its
 * income lands in: it can only be stopped or sent to another account. An
 * account it is moved to is one the forecast includes, or one of its own
 * two, in the same currency.
 */
class StoreForecastTransferRequest extends ForecastTransferRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'scope' => ['required', Rule::in(['month', 'from_here'])],
            'amount' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_AMOUNT, Rule::prohibitedIf($this->boolean('estimate'))],
            'estimate' => ['sometimes', 'boolean'],
            'new_from_account_id' => ['nullable', 'string'],
            'new_to_account_id' => ['nullable', 'string'],
        ];
    }

    public function after(): array
    {
        return [
            ...parent::after(),
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if ($this->amount() === null && ! $this->backToEstimatedAmount() && $this->sentAccounts() === []) {
                    $validator->errors()->add('amount', __('There is nothing to change.'));
                }

                if ($this->transfer()->followsIncome() && (int) $this->input('amount') > 0) {
                    $validator->errors()->add('amount', __('This transfer follows your income, so it has no amount of its own: stop it or change where it goes.'));
                }

                foreach ($this->accountErrors() as $field => $message) {
                    $validator->errors()->add($field, $message);
                }
            },
        ];
    }

    /**
     * What is wrong with the accounts the transfer is moved to, by the
     * field that was sent.
     *
     * @return array<string, string>
     */
    private function accountErrors(): array
    {
        $new = $this->newAccounts();

        if ($new === null) {
            return [];
        }

        $transfer = $this->transfer();
        $sent = $this->sentAccounts();
        $own = [$transfer->fromAccountId, $transfer->toAccountId];
        $allowed = [...$this->includedAccountIds(), ...$own];
        $currencies = Account::query()->where('user_id', $this->user()->id)->whereKey([...$new, ...$own])->pluck('currency_code', 'id');
        $errors = [];

        foreach ($sent as $field => $accountId) {
            if (! in_array($accountId, $allowed, true)) {
                $errors[$field] = __('Choose one of the accounts in your forecast.');
            } elseif ($currencies->get($accountId) !== $currencies->get($transfer->fromAccountId)) {
                $errors[$field] = __('A transfer only moves between accounts in the same currency.');
            }
        }

        if ($new[0] === $new[1]) {
            $errors[array_key_last($sent)] ??= __('Choose two different accounts.');
        }

        if ($transfer->followsIncome() && $new[0] !== $transfer->fromAccountId) {
            $errors['new_from_account_id'] = __('This transfer follows the income that lands in its account: only where it goes can change.');
        }

        return $errors;
    }

    /**
     * The accounts the request names, by field: either side on its own.
     *
     * @return array<string, string>
     */
    private function sentAccounts(): array
    {
        return array_map(strval(...), array_filter($this->only(['new_from_account_id', 'new_to_account_id']), fn (mixed $accountId): bool => $accountId !== null));
    }

    public function fromHere(): bool
    {
        return $this->input('scope') === 'from_here';
    }

    public function amount(): ?int
    {
        return $this->input('amount') === null ? null : (int) $this->input('amount');
    }

    /**
     * Whether the figure goes back to what the history gives, from the
     * month on.
     */
    public function backToEstimatedAmount(): bool
    {
        return $this->boolean('estimate');
    }

    public function changesAccounts(): bool
    {
        return $this->sentAccounts() !== [];
    }

    /**
     * The account it leaves instead, or null to leave that side as it is.
     */
    public function newFromAccountId(): ?string
    {
        return $this->sentAccounts()['new_from_account_id'] ?? null;
    }

    /**
     * The account it goes to instead, or null to leave that side as it is.
     */
    public function newToAccountId(): ?string
    {
        return $this->sentAccounts()['new_to_account_id'] ?? null;
    }

    /**
     * The accounts the transfer would move between, as they read now, or
     * null when neither changes: what the request is validated against.
     * A side that was not sent stays as it is in force that month, so a
     * form opened before another edit does not undo it; the writer reads
     * it again when it stores the change.
     *
     * @return array{0: string, 1: string}|null From, to.
     */
    private function newAccounts(): ?array
    {
        $sent = $this->sentAccounts();

        if ($sent === []) {
            return null;
        }

        [$from, $to] = app(TransferAdjustmentWriter::class)->accountsIn($this->user(), $this->transfer(), $this->month());

        return [$sent['new_from_account_id'] ?? $from, $sent['new_to_account_id'] ?? $to];
    }
}
