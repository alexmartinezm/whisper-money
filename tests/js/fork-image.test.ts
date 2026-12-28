/**
 * What the fork's builds and defaults must never do: deploy, publish outside
 * the fork or report to upstream. Only GitHub runs the workflows, so these read
 * the files.
 */

import { existsSync, globSync, readFileSync } from 'fs';
import { join, resolve } from 'path';
import { describe, expect, it } from 'vitest';

const root = resolve(__dirname, '../..');
const read = (file: string) => readFileSync(join(root, file), 'utf8');

const WORKFLOWS = globSync('.github/workflows/*.yml', { cwd: root });
const COMPOSE_FILES = [
    'docker-compose.production.yml',
    'templates/coolify/whisper-money.yaml',
];
const IMAGE = read('.github/workflows/rust-image.yml');

describe('nothing deploys or publishes outside the fork', () => {
    it.each([
        ...WORKFLOWS,
        ...globSync('.github/actions/*/action.yml', { cwd: root }),
        ...globSync('docker/rust/*.{sh,conf}', { cwd: root }),
        ...COMPOSE_FILES,
        'Dockerfile.rust',
    ])('%s names neither Coolify nor upstream', (file) => {
        expect(read(file)).not.toMatch(
            /coolify|ghcr\.io\/whisper-money\/|https:\/\/whisper\.money/i,
        );
    });

    it('has no deploy script', () => {
        expect(existsSync(join(root, 'docker/rust/deploy-production.sh'))).toBe(
            false,
        );
    });

    it.each(['ci', 'rust-cache', 'rust-image'])(
        '%s runs on pushes to main and feat/rust',
        (name) => {
            const push = /^ {2}push:\n(?: {4}.*\n)+/m.exec(
                read(`.github/workflows/${name}.yml`),
            )?.[0];

            expect(push).toMatch(/^ {6}- main$/m);
            expect(push).toMatch(/^ {6}- feat\/rust$/m);
            expect(push).not.toContain('tags:');
        },
    );

    it('publishes rust-<commit>, and latest only from main, for amd64 alone', () => {
        expect(IMAGE.match(/type=(sha|raw|ref|semver).*/g)).toEqual([
            'type=sha,prefix=rust-',
            "type=raw,value=latest,enable=${{ github.ref == 'refs/heads/main' }}",
        ]);
        expect(IMAGE.match(/images: .*/g)).toEqual([
            'images: ghcr.io/${{ github.repository }}',
        ]);
        expect(IMAGE.match(/platforms: .*/g)).toEqual([
            'platforms: linux/amd64',
        ]);
        expect(IMAGE).not.toContain('arm');
    });
});

describe('the Sentry auth token of the image', () => {
    const instructions = read('Dockerfile.rust')
        .replace(/^\s*#.*\n/gm, '')
        .split(/(?<!\\)\n/);

    it('is never a build argument or an environment variable', () => {
        const declarations = instructions.filter((line) =>
            /^(ARG|ENV)\s/i.test(line),
        );

        expect(declarations).not.toEqual([]);
        expect(declarations.join('\n')).not.toContain('SENTRY_AUTH_TOKEN');
        expect(IMAGE).not.toMatch(/^\s*SENTRY_AUTH_TOKEN=/m);
    });

    it('comes as an optional secret, with the organization and the project beside it', () => {
        const build = instructions.find((line) => line.includes('build:ssr'));

        expect(build).toContain(
            '--mount=type=secret,id=sentry_auth_token,env=SENTRY_AUTH_TOKEN',
        );
        expect(build).not.toContain('required');
        expect(instructions).toEqual(
            expect.arrayContaining(['ARG SENTRY_ORG', 'ARG SENTRY_PROJECT']),
        );
    });
});

describe('telemetry is off unless asked for', () => {
    it.each(COMPOSE_FILES)('in %s', (file) => {
        expect(read(file)).toContain(
            'TELEMETRY_ENABLED=${TELEMETRY_ENABLED:-false}',
        );
    });

    it('in the example files, which name no host of upstream to report to', () => {
        expect(read('.env.production.example')).toMatch(
            /^TELEMETRY_ENABLED=false$/m,
        );
        expect(read('.env.example')).toMatch(/^VITE_POSTHOG_ENABLED=false$/m);
        expect(read('.env.example')).toMatch(/^VITE_POSTHOG_HOST=$/m);
    });
});
