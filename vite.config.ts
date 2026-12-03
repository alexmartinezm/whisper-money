import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import { sentryVitePlugin } from '@sentry/vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

// Only upload source maps when the build has a Sentry auth token (the
// production image build, see Dockerfile.production). The same flag gates map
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

export default defineConfig({
    envPrefix: ['VITE_', 'SENTRY_LARAVEL_DSN'],
    build: {
        // 'hidden' emits maps for upload but omits the sourceMappingURL comment,
        // so browsers never fetch them even in the window before they're deleted.
        sourcemap: sentryUpload ? 'hidden' : false,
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
        react({
            babel: {
                plugins: ['babel-plugin-react-compiler'],
            },
        }),
        tailwindcss(),
        wayfinder({
            formVariants: true,
        }),
        ...(sentryUpload
            ? [
                  sentryVitePlugin({
                      // The EU region unless the build names another one.
                      url: process.env.SENTRY_URL || 'https://de.sentry.io/',
                      authToken: sentryAuthToken,
                      org: sentryOrg,
                      // Frontend JS errors are captured into the project of
                      // SENTRY_LARAVEL_DSN (see app.tsx Sentry.init), so maps
                      // must be uploaded there to symbolicate them.
                      project: sentryProject,
                      // Nothing here creates the release: naming it only ties
                      // the uploaded maps to SENTRY_RELEASE instead of a git
                      // SHA the Docker build can't see (`|| undefined` so an
                      // empty ARG falls back to the default).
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
    esbuild: {
        jsx: 'automatic',
    },
});
