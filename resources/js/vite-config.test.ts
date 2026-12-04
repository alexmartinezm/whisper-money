// @vitest-environment node
import type { UserConfig } from 'vite';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
    type MockInstance,
} from 'vitest';

const sentryVitePlugin = vi.hoisted(() =>
    vi.fn((options: Record<string, unknown>) => ({
        name: 'sentry-stub',
        options,
    })),
);

vi.mock('@sentry/vite-plugin', () => ({ sentryVitePlugin }));
vi.mock('@laravel/vite-plugin-wayfinder', () => ({
    wayfinder: () => ({ name: 'wayfinder-stub' }),
}));
vi.mock('laravel-vite-plugin', () => ({
    default: () => ({ name: 'laravel-stub' }),
}));
vi.mock('@tailwindcss/vite', () => ({
    default: () => ({ name: 'tailwind-stub' }),
}));
vi.mock('@vitejs/plugin-react', () => ({
    default: () => ({ name: 'react-stub' }),
    reactCompilerPreset: () => ({ name: 'react-compiler-preset-stub' }),
}));
vi.mock('@rolldown/plugin-babel', () => ({
    default: (options: Record<string, unknown>) => ({
        name: 'babel-stub',
        options,
    }),
}));

const SENTRY_VARIABLES = [
    'SENTRY_AUTH_TOKEN',
    'SENTRY_UPLOAD_REQUIRED',
    'SENTRY_RELEASE',
    'SENTRY_URL',
    'SENTRY_ORG',
    'SENTRY_PROJECT',
];

/**
 * vite.config.ts reads the environment when it is imported, so every case
 * imports a fresh copy.
 */
async function loadConfig(): Promise<UserConfig> {
    vi.resetModules();

    return (await import('../../vite.config')).default as UserConfig;
}

function sentryOptions(): Record<string, unknown> {
    return sentryVitePlugin.mock.calls[0][0];
}

/**
 * What a build that uploads has in its environment.
 */
function stubUploadEnvironment(): void {
    vi.stubEnv('SENTRY_AUTH_TOKEN', 'token');
    vi.stubEnv('SENTRY_ORG', 'my-org');
    vi.stubEnv('SENTRY_PROJECT', 'my-project');
}

describe('vite.config.ts build pipeline', () => {
    beforeEach(() => {
        SENTRY_VARIABLES.forEach((name) => vi.stubEnv(name, ''));
    });

    afterEach(() => {
        vi.unstubAllEnvs();
    });

    it('runs the React Compiler through Babel', async () => {
        const config = await loadConfig();

        expect(config.plugins).toContainEqual({
            name: 'babel-stub',
            options: { presets: [{ name: 'react-compiler-preset-stub' }] },
        });
    });

    it("keeps Vite 7's browser target floor", async () => {
        const config = await loadConfig();

        expect(config.build?.target).toEqual([
            'chrome107',
            'edge107',
            'firefox104',
            'safari16',
        ]);
    });

    it('builds the widget preview for the same browser floor as the app', async () => {
        vi.resetModules();

        const preview = (await import('../../vite.widget-preview.config'))
            .default as UserConfig;
        const app = await loadConfig();

        expect(preview.build?.target).toEqual(app.build?.target);
    });
});

describe('vite.config.ts and Sentry source maps', () => {
    let warn: MockInstance;

    beforeEach(() => {
        sentryVitePlugin.mockClear();
        SENTRY_VARIABLES.forEach((name) => vi.stubEnv(name, ''));
        // Unset, as in a build that does not name it; restored afterwards.
        vi.stubEnv('SENTRY_CLI_NO_TELEMETRY', undefined);
        warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    });

    afterEach(() => {
        warn.mockRestore();
        vi.unstubAllEnvs();
    });

    it('emits no source maps and loads no Sentry plugin without a token', async () => {
        const config = await loadConfig();

        expect(config.build?.sourcemap).toBe(false);
        expect(sentryVitePlugin).not.toHaveBeenCalled();
        expect(process.env.SENTRY_CLI_NO_TELEMETRY).toBeUndefined();
        expect(warn).not.toHaveBeenCalled();
    });

    it('sends nothing from the build but the source-map upload', async () => {
        stubUploadEnvironment();

        await loadConfig();

        expect(sentryOptions().telemetry).toBe(false);
        expect(process.env.SENTRY_CLI_NO_TELEMETRY).toBe('1');
    });

    it.each(['', '0', 'true'])(
        'turns the CLI library telemetry off whatever the build passed (%j)',
        async (passed) => {
            stubUploadEnvironment();
            vi.stubEnv('SENTRY_CLI_NO_TELEMETRY', passed);

            await loadConfig();

            expect(process.env.SENTRY_CLI_NO_TELEMETRY).toBe('1');
        },
    );

    it('never exposes the auth token to the client bundle', async () => {
        const config = await loadConfig();

        expect(config.envPrefix).toEqual(['VITE_', 'SENTRY_LARAVEL_DSN']);
        expect(
            [config.envPrefix].flat().filter((prefix) => {
                return 'SENTRY_AUTH_TOKEN'.startsWith(String(prefix));
            }),
        ).toEqual([]);
    });

    it('emits hidden source maps and deletes them after the upload', async () => {
        stubUploadEnvironment();

        const config = await loadConfig();

        expect(config.build?.sourcemap).toBe('hidden');
        expect(sentryOptions()).toMatchObject({
            authToken: 'token',
            sourcemaps: { filesToDeleteAfterUpload: ['**/*.js.map'] },
        });
        expect(warn).not.toHaveBeenCalled();
    });

    it('uploads to the organization and project the build names, in the EU region unless it names another', async () => {
        stubUploadEnvironment();

        await loadConfig();

        expect(sentryOptions()).toMatchObject({
            url: 'https://de.sentry.io/',
            org: 'my-org',
            project: 'my-project',
        });

        sentryVitePlugin.mockClear();
        vi.stubEnv('SENTRY_URL', 'https://sentry.example.test/');

        await loadConfig();

        expect(sentryOptions()).toMatchObject({
            url: 'https://sentry.example.test/',
        });
    });

    it.each(['SENTRY_ORG', 'SENTRY_PROJECT'])(
        'uploads nothing and says so when the token comes without %s',
        async (missing) => {
            stubUploadEnvironment();
            vi.stubEnv(missing, '');

            const config = await loadConfig();

            expect(config.build?.sourcemap).toBe(false);
            expect(sentryVitePlugin).not.toHaveBeenCalled();
            expect(process.env.SENTRY_CLI_NO_TELEMETRY).toBeUndefined();
            expect(warn).toHaveBeenCalledWith(
                'SENTRY_AUTH_TOKEN is set but SENTRY_ORG or SENTRY_PROJECT is empty: source maps are not uploaded.',
            );
        },
    );

    it('names the release after SENTRY_RELEASE and never creates it or sets its commits', async () => {
        stubUploadEnvironment();
        vi.stubEnv('SENTRY_RELEASE', 'whisper-money@abc123');

        await loadConfig();

        expect(sentryOptions().release).toEqual({
            name: 'whisper-money@abc123',
            create: false,
            finalize: false,
            setCommits: false,
        });
    });

    it('leaves the release name to the plugin when SENTRY_RELEASE is empty', async () => {
        stubUploadEnvironment();

        await loadConfig();

        expect(sentryOptions().release).toMatchObject({ name: undefined });
    });

    it('lets a failed upload pass by default', async () => {
        stubUploadEnvironment();

        await loadConfig();

        expect(sentryOptions().errorHandler).toBeUndefined();
    });

    it('fails the build on a failed upload when the upload is required', async () => {
        stubUploadEnvironment();
        vi.stubEnv('SENTRY_UPLOAD_REQUIRED', 'true');

        await loadConfig();

        const errorHandler = sentryOptions().errorHandler as (
            error: Error,
        ) => never;

        expect(() => errorHandler(new Error('upload failed'))).toThrow(
            'upload failed',
        );
    });

    it('refuses to load when the upload is required and the token is missing', async () => {
        vi.stubEnv('SENTRY_UPLOAD_REQUIRED', 'true');

        await expect(loadConfig()).rejects.toThrow(
            'SENTRY_UPLOAD_REQUIRED is set but SENTRY_AUTH_TOKEN is empty',
        );
    });

    it('refuses to load when the upload is required and the token comes without its project', async () => {
        stubUploadEnvironment();
        vi.stubEnv('SENTRY_PROJECT', '');
        vi.stubEnv('SENTRY_UPLOAD_REQUIRED', 'true');

        await expect(loadConfig()).rejects.toThrow(
            'SENTRY_AUTH_TOKEN is set but SENTRY_ORG or SENTRY_PROJECT is empty',
        );
    });
});
