import posthog from 'posthog-js';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { captureEvent, initializePostHog } from './posthog';

vi.mock('posthog-js', () => ({
    default: { capture: vi.fn(), init: vi.fn(), register: vi.fn() },
}));

describe('a build that sets no more than a PostHog key', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        vi.stubEnv('VITE_POSTHOG_API_KEY', 'phc_test');
        vi.stubEnv('VITE_POSTHOG_HOST', '');
        vi.stubEnv('VITE_POSTHOG_UI_HOST', '');
    });

    afterEach(() => {
        vi.unstubAllEnvs();
    });

    it.each([undefined, ''])(
        'sends nothing until PostHog is turned on (%j)',
        (enabled) => {
            vi.stubEnv('VITE_POSTHOG_ENABLED', enabled);

            initializePostHog();
            captureEvent('upgrade_checkout_started');

            expect(posthog.init).not.toHaveBeenCalled();
            expect(posthog.capture).not.toHaveBeenCalled();
        },
    );

    it("sends to PostHog itself, never through upstream's proxy", () => {
        vi.stubEnv('VITE_POSTHOG_ENABLED', 'true');

        initializePostHog();

        expect(posthog.init).toHaveBeenCalledWith(
            'phc_test',
            expect.objectContaining({
                api_host: 'https://eu.i.posthog.com',
                ui_host: 'https://eu.posthog.com',
            }),
        );
    });
});
