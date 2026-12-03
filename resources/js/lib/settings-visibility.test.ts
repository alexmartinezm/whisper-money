import { describe, expect, it } from 'vitest';
import { settingsVisibility } from './settings-visibility';

describe('settingsVisibility', () => {
    it('offers every conditional page to a regular account', () => {
        expect(
            settingsVisibility({
                subscriptionsEnabled: true,
                isDemoAccount: false,
                showFullImport: true,
            }),
        ).toEqual({
            aiConnector: true,
            api: true,
            userAccount: true,
            notifications: true,
            managePlan: true,
            fullImport: true,
            deleteAccount: true,
        });
    });

    it('offers the demo account none of them', () => {
        expect(
            settingsVisibility({
                subscriptionsEnabled: true,
                isDemoAccount: true,
                showFullImport: true,
            }),
        ).toEqual({
            aiConnector: false,
            api: false,
            userAccount: false,
            notifications: false,
            managePlan: false,
            fullImport: false,
            deleteAccount: false,
        });
    });

    it('hides the plan without subscriptions and the import outside its window', () => {
        expect(
            settingsVisibility({
                subscriptionsEnabled: false,
                isDemoAccount: false,
                showFullImport: false,
            }),
        ).toMatchObject({ managePlan: false, fullImport: false });
    });
});
