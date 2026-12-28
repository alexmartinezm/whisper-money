import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import babel from '@rolldown/plugin-babel';
import { sentryVitePlugin } from '@sentry/vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import react, { reactCompilerPreset } from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

// Only upload source maps when the build has a Sentry auth token (the
// production image build, see Dockerfile.rust). The same flag gates map
// generation, so a build without the token never emits .js.map files there is
// nothing to leak into public/build/assets/.
const sentryAuthToken = process.env.SENTRY_AUTH_TOKEN;

// The plugin only logs a failed upload and lets the build pass, which ships
// bundles with debug IDs Sentry has never seen. A build that sets
// SENTRY_UPLOAD_REQUIRED=true fails instead; the default is lenient.
const sentryUploadRequired = process.env.SENTRY_UPLOAD_REQUIRED === 'true';

if (sentryUploadRequired && !sentryAuthToken) {
    throw new Error(
        'SENTRY_UPLOAD_REQUIRED is set but SENTRY_AUTH_TOKEN is empty: source maps would not be uploaded.',
    );
}

// Each instance uploads to its own Sentry, so the build names the organization
// and the project. A token without them uploads nothing, instead of being sent
// to a project it has no access to.
const sentryOrg = process.env.SENTRY_ORG;
const sentryProject = process.env.SENTRY_PROJECT;
const sentryUpload = Boolean(sentryAuthToken && sentryOrg && sentryProject);

if (sentryAuthToken && !sentryUpload) {
    const message =
        'SENTRY_AUTH_TOKEN is set but SENTRY_ORG or SENTRY_PROJECT is empty: source maps are not uploaded.';

    if (sentryUploadRequired) {
        throw new Error(message);
    }

    console.warn(message);
}

// Nothing but the source-map upload leaves the build: the plugin's telemetry
// is off (`telemetry: false` below), and so is the usage telemetry of the
// Sentry CLI library it uploads with, which reads this variable from the
// process environment on every call. Only "1" turns it off, so whatever the
// build passed is replaced.
if (sentryUpload) {
    process.env.SENTRY_CLI_NO_TELEMETRY = '1';
}

export default defineConfig({
    envPrefix: ['VITE_', 'SENTRY_LARAVEL_DSN'],
    build: {
        // 'hidden' emits maps for upload but omits the sourceMappingURL comment,
        // so browsers never fetch them even in the window before they're deleted.
        sourcemap: sentryUpload ? 'hidden' : false,
        // Vite 7's default ('baseline-widely-available' at the time). Vite 8
        // raised it to Chrome 111 / Safari 16.4, which would stop lowering the
        // syntax iOS 16.0-16.3 still needs: keep the floor we shipped with.
        target: ['chrome107', 'edge107', 'firefox104', 'safari16'],
    },
    plugins: [
        laravel({
            // widgets.css is the precompiled stylesheet for user widgets, loaded
            // only where they render (see resources/css/widgets.css).
            input: [
                'resources/css/app.css',
                'resources/css/widgets.css',
                'resources/js/app.tsx',
            ],
            ssr: 'resources/js/ssr.tsx',
            refresh: true,
        }),
        react(),
        // plugin-react 6 no longer runs Babel: React Compiler goes through
        // @rolldown/plugin-babel with the preset it exports.
        babel({ presets: [reactCompilerPreset()] }),
        tailwindcss(),
        wayfinder({
            // The Rust backend's `wayfinder:generate` (package.json), unless
            // this names another command, such as an already built binary.
            command: process.env.WAYFINDER_COMMAND || 'bun run --silent wayfinder',
            patterns: ['rust/resources/wayfinder/routes.txt'],
            formVariants: true,
        }),
        ...(sentryUpload
            ? [
                  sentryVitePlugin({
                      // The EU region unless the build names another one.
                      url: process.env.SENTRY_URL || 'https://de.sentry.io/',
                      telemetry: false,
                      authToken: sentryAuthToken,
                      org: sentryOrg,
                      // Frontend JS errors are captured into the project of
                      // SENTRY_LARAVEL_DSN (see app.tsx Sentry.init), so maps
                      // must be uploaded there to symbolicate them.
                      project: sentryProject,
                      // CI creates and finalizes the release with the Sentry CLI;
                      // naming it here ties the uploaded maps to the same
                      // release instead of a git SHA the Docker build can't see
                      // (`|| undefined` so an empty ARG falls back to the default).
                      release: {
                          name: process.env.SENTRY_RELEASE || undefined,
                          create: false,
                          finalize: false,
                          setCommits: false,
                      },
                      errorHandler: sentryUploadRequired
                          ? (error: Error): never => {
                                throw error;
                            }
                          : undefined,
                      sourcemaps: {
                          filesToDeleteAfterUpload: ['**/*.js.map'],
                      },
                  }),
              ]
            : []),
    ],
    oxc: {
        jsx: { runtime: 'automatic' },
    },
});
