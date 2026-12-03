import { afterEach, describe, expect, it, vi } from 'vitest';
import { loadBrokerLinks, saveBrokerLink } from './import-config-storage';

const axiosMock = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }));

vi.mock('axios', () => ({ default: axiosMock }));

const link = {
    broker: 'trade_republic',
    lastImportedAt: '2026-02-01T10:00:00.000Z',
    lastValueMinor: 130_000,
    lastValueDate: '2026-02-01',
    lastInvestedMinor: 100_000,
} as const;

function failure(): Error {
    return Object.assign(new Error('Request failed'), {
        config: { data: JSON.stringify({ type: 'broker', config: link }) },
    });
}

describe('import config storage', () => {
    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('logs only the message when a broker link cannot be saved, never the figures it sent', async () => {
        const error = failure();
        axiosMock.put.mockRejectedValueOnce(error);
        const log = vi.spyOn(console, 'error').mockImplementation(() => {});

        await saveBrokerLink('a1', link);

        expect(log).toHaveBeenCalledWith(
            'Failed to save broker import configuration:',
            'Request failed',
        );
        expect(log.mock.calls.flat()).not.toContain(error);
    });

    it('reads no link and logs only the message when the links cannot be loaded', async () => {
        const error = failure();
        axiosMock.get.mockRejectedValueOnce(error);
        const log = vi.spyOn(console, 'error').mockImplementation(() => {});

        await expect(loadBrokerLinks()).resolves.toEqual([]);

        expect(log).toHaveBeenCalledWith(
            'Failed to load broker import links:',
            'Request failed',
        );
        expect(log.mock.calls.flat()).not.toContain(error);
    });

    it('reads the links of every account', async () => {
        axiosMock.get.mockResolvedValueOnce({
            data: { data: [{ account_id: 'a1', config: link }] },
        });

        await expect(loadBrokerLinks()).resolves.toEqual([
            { accountId: 'a1', config: link },
        ]);
        expect(axiosMock.get).toHaveBeenCalledWith(
            expect.stringContaining('/api/import-configs?type=broker'),
        );
    });
});
