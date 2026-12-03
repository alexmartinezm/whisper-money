import { readBrokerGrid } from '@/lib/broker-imports/read';
import { type BrokerGrid } from '@/lib/broker-imports/types';
import { type Account } from '@/types/account';
import { readFileSync } from 'node:fs';

/** A file from `resources/js/lib/__fixtures__`, as the browser would hand it over. */
export function fixtureFile(name: string): File {
    return new File(
        [new Uint8Array(readFileSync(`resources/js/lib/__fixtures__/${name}`))],
        name,
    );
}

/** A fixture read into its grid. Every fixture is synthetic: no real person in it. */
export function fixtureGrid(name: string): Promise<BrokerGrid> {
    return readBrokerGrid(fixtureFile(name));
}

/** A manual account as the import drawer is handed it, changed by `overrides`. */
export function testAccount(overrides: Partial<Account> = {}): Account {
    return {
        id: 'account',
        name: 'Account',
        name_iv: null,
        encrypted: false,
        bank: null,
        type: 'checking',
        currency_code: 'EUR',
        banking_connection_id: null,
        external_account_id: null,
        linked_at: null,
        ...overrides,
    };
}
