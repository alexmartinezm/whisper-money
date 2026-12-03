<?php

/**
 * Dockerfile.production is built by Coolify, never by CI, so nothing else
 * fails when the way it handles the Sentry auth token regresses. These read
 * the file itself.
 *
 * @return list<string> each instruction with its continuation lines, comments left out
 */
function productionImageInstructions(): array
{
    $lines = array_filter(
        explode("\n", file_get_contents(__DIR__.'/../../Dockerfile.production')),
        fn (string $line): bool => ! str_starts_with(ltrim($line), '#'),
    );

    return array_values(array_filter(array_map(
        trim(...),
        preg_split('/(?<!\\\\)\n/', implode("\n", $lines)),
    )));
}

/**
 * @return list<string>
 */
function productionImageRunSteps(): array
{
    return array_values(array_filter(
        productionImageInstructions(),
        fn (string $instruction): bool => str_starts_with($instruction, 'RUN '),
    ));
}

/**
 * The instruction that builds the frontend.
 */
function productionAssetBuildStep(): string
{
    return collect(productionImageRunSteps())
        ->first(fn (string $step): bool => str_contains($step, 'bun run build:ssr'), '');
}

test('the Sentry auth token is never a build argument or an environment variable of the image', function () {
    $declarations = array_filter(
        productionImageInstructions(),
        fn (string $instruction): bool => preg_match('/^(ARG|ENV)\s/', $instruction) === 1,
    );

    expect($declarations)->not->toBeEmpty();

    foreach ($declarations as $declaration) {
        expect($declaration)->not->toContain('SENTRY_AUTH_TOKEN');
    }
});

/**
 * Coolify's build secrets add their mounts to every RUN whose first line
 * mounts no secret yet and skip the ones that do. The first step mounts an
 * unused secret, so it only sees the token when it arrived as a build
 * argument, which the image history would keep.
 */
test('the first step stops the build when the Sentry auth token arrives as a build argument', function () {
    $guard = productionImageRunSteps()[0];

    expect(strtok($guard, "\n"))->toStartWith('RUN --mount=type=secret,')
        ->and($guard)
        ->toContain('test -z "${SENTRY_AUTH_TOKEN:-}"')
        ->toContain('exit 1');
});

test('the step that builds the assets deletes any source map left behind', function () {
    expect(productionAssetBuildStep())
        ->toContain("&& find public/build bootstrap/ssr -name '*.map' -delete")
        ->toContain('&& rm -rf /tmp/sentry-bundler-plugin-upload-*');
});

/**
 * A mount written on the asset build would make Coolify skip it, and cut it
 * off from the other build-time variables it bakes into the bundle.
 */
test('the step that builds the assets mounts no secret of its own', function () {
    expect(productionAssetBuildStep())
        ->not->toBeEmpty()
        ->not->toContain('--mount=');
});
