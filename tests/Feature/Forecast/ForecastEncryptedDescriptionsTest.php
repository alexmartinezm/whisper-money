<?php

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Forecast\Data\ForecastCandidate;
use App\Services\Forecast\DescriptionFingerprint;
use App\Services\Forecast\ForecastCalendar;
use App\Services\Forecast\ForecastHistory;
use App\Services\Forecast\RecurringDetector;
use App\Services\Forecast\TransferPairer;

/*
 * This instance still holds transactions whose description was encrypted on
 * the user's device: `description_iv` is set and `description` is ciphertext.
 * The forecast never reads that text. Such a charge is recognised by its
 * creditor name when the bank gave one and by amount and day otherwise, and a
 * suggestion is never named after ciphertext.
 */

const ENCRYPTED_DESCRIPTION = 'kJhGfDsAqWeRtYuIoPzXcVbNm';

/**
 * Eight monthly charges on the 1st, from April 2026, each with an encrypted
 * description.
 *
 * @param  array<string, mixed>  $attributes
 * @return list<Transaction>
 */
function encryptedForecastMonthlyCharges(Account $account, array $attributes = []): array
{
    $charges = [];

    foreach ([-80000, -80000, -80000, -80000, -81000, -80000, -80000, -80000] as $index => $amount) {
        $charges[] = forecastCharge($account, ForecastCalendar::addMonths('2026-04-01', $index), $amount, ENCRYPTED_DESCRIPTION, null, [
            'description_iv' => 'MTIzNDU2Nzg5MDEy',
            ...$attributes,
        ]);
    }

    return $charges;
}

/**
 * What the recurring detector finds in the last 18 months, as the "What you
 * pay every month" card reads it: since #1432 the review suggests yearly
 * payments only.
 *
 * @return list<ForecastCandidate>
 */
function encryptedForecastCandidates(User $user): array
{
    $transactions = app(ForecastHistory::class)->transactions($user, $user->current_space_id, ForecastCalendar::monthStart('2026-11-26', -18), '2026-11-26');

    return app(RecurringDetector::class)->detect(app(DescriptionFingerprint::class)->groups($transactions), app(TransferPairer::class)->pair($transactions), '2026-11-26');
}

beforeEach(function () {
    $this->user = User::factory()->create(['currency_code' => 'EUR']);
    $this->account = Account::factory()->create(['user_id' => $this->user->id, 'type' => AccountType::Checking, 'currency_code' => 'EUR']);
});

it('reads no fingerprint from an encrypted description', function () {
    $fingerprint = app(DescriptionFingerprint::class);
    $encrypted = encryptedForecastMonthlyCharges($this->account)[0];
    $plain = forecastCharge($this->account, '2026-04-01', -80000, ENCRYPTED_DESCRIPTION);

    expect($fingerprint->ofTransaction($encrypted))->toBe('')
        // The same text in a plain row is a fingerprint: only the IV tells them apart.
        ->and($fingerprint->ofTransaction($plain))->toBe(mb_strtolower(ENCRYPTED_DESCRIPTION));
});

it('recognises encrypted charges by amount and day, and names the suggestion after nothing', function () {
    $charges = encryptedForecastMonthlyCharges($this->account);

    $candidates = encryptedForecastCandidates($this->user);

    expect($candidates)->toHaveCount(1)
        ->and($candidates[0]->fingerprint)->toBeNull()
        ->and($candidates[0]->name)->toBe('')
        ->and($candidates[0]->amount)->toBe(-80000)
        ->and($candidates[0]->identity())->toBe('~'.$this->account->id.':out:1')
        ->and($candidates[0]->transactionIds)->toBe(array_map(fn (Transaction $charge): string => $charge->id, $charges));
});

it('still recognises an encrypted charge by the creditor name the bank gave', function () {
    encryptedForecastMonthlyCharges($this->account, ['creditor_name' => 'Endesa Energía S.A.']);

    $candidates = encryptedForecastCandidates($this->user);

    expect($candidates)->toHaveCount(1)
        ->and($candidates[0]->fingerprint)->toBe('endesa energía')
        ->and($candidates[0]->name)->toBe('Endesa Energía S.A.');
});
