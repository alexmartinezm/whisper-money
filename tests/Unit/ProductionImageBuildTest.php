<?php

/**
 * Dockerfile.production is built by Coolify, never by CI, so nothing else
 * fails when the way it handles the Sentry auth token regresses. These read
 * the file itself.
 */
function productionDockerfile(): string
{
    return file_get_contents(__DIR__.'/../../Dockerfile.production');
}

/**
 * The instruction that builds the frontend, with its continuation lines.
 */
function productionAssetBuildStep(): string
{
    preg_match('/^RUN (?:[^\n]*\\\\\n)*[^\n]*bun run build:ssr(?:[^\n]*\\\\\n)*[^\n]*$/m', productionDockerfile(), $step);

    return $step[0] ?? '';
}

test('the Sentry auth token is never a build argument or an environment variable of the image', function () {
    expect(productionDockerfile())->not->toMatch('/^\s*(ARG|ENV)\s[^\n]*SENTRY_AUTH_TOKEN/m');
});

test('the step that builds the assets deletes any source map left behind', function () {
    expect(productionAssetBuildStep())
        ->toContain('bun run build:ssr')
        ->toContain("find public/build bootstrap/ssr -name '*.map' -delete");
});

/**
 * Coolify's build secrets add their mounts to every RUN that mounts no secret
 * yet and skip the ones that do. A mount written here would cut the asset
 * build off from the other build-time variables it bakes into the bundle.
 */
test('the step that builds the assets mounts no secret of its own', function () {
    expect(productionAssetBuildStep())
        ->not->toBeEmpty()
        ->not->toContain('--mount=');
});
