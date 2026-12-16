<?php

namespace App\Http\Controllers\OpenBanking\Concerns;

use App\Enums\BankingConnectionStatus;
use App\Models\Bank;
use App\Models\BankingConnection;
use App\Models\User;
use App\Services\AccountUserCurrencyService;
use App\Support\BankLogo;

trait CreatesAccountsFromPending
{
    /**
     * The shared bank row (`user_id = null`) for the connection's institution,
     * created on first use. Its logo is filled from the connection only when the
     * row has none yet and the connection's logo is on the accepted list.
     */
    private function sharedBankFor(BankingConnection $connection): Bank
    {
        $logo = BankLogo::acceptedOrNull($connection->aspsp_logo);

        $bank = Bank::firstOrCreate(
            ['name' => $connection->aspsp_name, 'user_id' => null],
            ['name' => $connection->aspsp_name, 'logo' => $logo],
        );

        if (! $bank->logo && $logo !== null) {
            $bank->update(['logo' => $logo]);
        }

        return $bank;
    }

    /**
     * Auto-create all pending accounts from a banking connection without user interaction.
     *
     * This resolves the correct account type based on the provider (Investment for
     * Indexa Capital, Binance, Bitpanda, and Coinbase; Checking for everything else) and clears the
     * pending data once accounts have been created.
     */
    private function createAccountsFromPending(User $user, BankingConnection $connection, AccountUserCurrencyService $accountUserCurrencyService): void
    {
        $bank = $this->sharedBankFor($connection);

        foreach ($connection->mappablePendingAccounts() as $accountData) {
            $this->createAccountFromPendingData($user, $connection, $bank, $accountData, $accountData['uid'], $accountUserCurrencyService);
        }

        $connection->update([
            'status' => BankingConnectionStatus::Active,
            'pending_accounts_data' => null,
        ]);
    }

    /**
     * One account from a connection's pending payload. The account type follows
     * the provider (Investment for Indexa Capital, Binance, Bitpanda and
     * Coinbase; Checking for everything else).
     *
     * @param  array<string, mixed>  $accountData
     */
    private function createAccountFromPendingData(
        User $user,
        BankingConnection $connection,
        Bank $bank,
        array $accountData,
        string $uid,
        AccountUserCurrencyService $accountUserCurrencyService,
    ): void {
        $account = $user->accounts()->create([
            'name' => $accountData['name']
                ?? $accountData['account_id']['iban']
                ?? $connection->aspsp_name.' Account',
            'name_iv' => null,
            'encrypted' => false,
            'bank_id' => $bank->id,
            'currency_code' => $accountUserCurrencyService->resolveImportedCurrency($accountData['currency'] ?? null, $user),
            'type' => $connection->provider->defaultAccountType()->value,
            'banking_connection_id' => $connection->id,
            'external_account_id' => $uid,
            'iban' => $accountData['account_id']['iban'] ?? null,
        ]);

        $accountUserCurrencyService->syncFromFirstAccount($account);
    }
}
