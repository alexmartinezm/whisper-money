import type { Account } from '@/types/account';
import { __ } from '@/utils/i18n';

/** Whether the stored name is still ciphertext of the old on-device encryption. */
export function hasEncryptedName(
    account: Pick<Account, 'name_iv' | 'encrypted'>,
): boolean {
    return account.encrypted || !!account.name_iv;
}

/**
 * The name to show for an account in a list or a sentence: "Encrypted
 * account" for one still encrypted on the owner's device, or sent empty by
 * the server for that reason (`Account::readableName()`), never a blank or
 * the ciphertext (sync adaptation).
 */
export function readableAccountName(
    account: Pick<Account, 'name' | 'name_iv' | 'encrypted'>,
): string {
    return hasEncryptedName(account) || account.name === ''
        ? __('Encrypted account')
        : account.name;
}
