import type { Label } from '@/types/label';
import { describe, expect, it } from 'vitest';
import { labelTrackingOptions } from './tracking-options';

describe('labelTrackingOptions', () => {
    it('dims the chip of an archived label a budget still tracks', () => {
        const options = labelTrackingOptions([
            { id: 'travel', name: 'Travel', color: 'blue', archived_at: null },
            {
                id: 'old-flat',
                name: 'Old flat',
                color: 'red',
                archived_at: '2026-02-01T00:00:00Z',
            },
        ] as Label[]);

        expect(
            options.map((option) => [
                option.label,
                option.badgeClassName?.includes('opacity-60'),
            ]),
        ).toEqual([
            ['Travel', false],
            ['Old flat', true],
        ]);
    });
});
