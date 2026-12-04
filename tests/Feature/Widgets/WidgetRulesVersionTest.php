<?php

use Illuminate\Support\Facades\File;

/**
 * The files the widget rules live in: every non-test source of the
 * validator, the files it reads from outside its folder, the script that
 * compiles with it, and the runtime hardening that backs it.
 *
 * @return list<string> paths relative to the project, sorted
 */
function widgetRuleSources(): array
{
    $validator = collect(File::files(base_path('resources/js/widgets/validator')))
        ->map(fn (SplFileInfo $file): string => 'resources/js/widgets/validator/'.$file->getFilename())
        ->reject(fn (string $path): bool => str_contains($path, '.test.'));

    return $validator
        ->push(
            'resources/js/widgets/runtime/harden-intrinsics.ts',
            'resources/js/widgets/import-prelude.ts',
            'resources/js/widgets/sanitize-chart-data.ts',
            'resources/js/widgets/sdk/widget-input.ts',
            'resources/js/widgets/widget-classes.json',
            'resources/js/lib/lucide-icons.ts',
            'scripts/widgets/compile-widget.ts',
        )
        ->sort()
        ->values()
        ->all();
}

/**
 * The packages whose version decides what the validator accepts: TypeScript
 * parses the widget and lucide names the icons. Their bun.lock lines.
 *
 * @return array<string, string> the line, by package
 */
function widgetRulePackages(): array
{
    $lock = (string) file_get_contents(base_path('bun.lock'));

    return collect(['lucide-react', 'typescript'])
        ->mapWithKeys(function (string $package) use ($lock): array {
            preg_match('/^    "'.preg_quote($package, '/').'": \[.*$/m', $lock, $line);

            return [$package => $line[0] ?? ''];
        })
        ->all();
}

/**
 * The project files a rule source imports by a relative or `@/` path.
 *
 * @return list<string>
 */
function widgetRuleImports(string $path): array
{
    preg_match_all("/from '((?:\\.{1,2}|@)\/[^']+)'/", (string) file_get_contents(base_path($path)), $matches);

    return collect($matches[1])
        ->map(function (string $specifier) use ($path): string {
            $target = str_starts_with($specifier, '@/')
                ? 'resources/js/'.substr($specifier, 2)
                : dirname($path).'/'.$specifier;
            $parts = [];

            foreach (explode('/', $target) as $part) {
                if ($part === '..') {
                    array_pop($parts);
                } elseif ($part !== '.') {
                    $parts[] = $part;
                }
            }

            $resolved = implode('/', $parts);

            return collect([$resolved, $resolved.'.ts', $resolved.'.tsx'])
                ->first(fn (string $candidate): bool => is_file(base_path($candidate)), $resolved);
        })
        ->values()
        ->all();
}

/** sha256 of the rule sources, as widgetRuleSourcesHash() computes it. */
const WIDGET_RULE_SOURCES_HASH = '632e61ff0fb8fcd22bc3f68f59d8ec88020ab1d48a0eee97d7f60d351bf1b6b1';

function widgetRuleSourcesHash(): string
{
    $context = hash_init('sha256');

    foreach (widgetRuleSources() as $path) {
        hash_update($context, $path."\n".str_replace("\r\n", "\n", (string) file_get_contents(base_path($path)))."\n");
    }

    foreach (widgetRulePackages() as $package => $line) {
        hash_update($context, "bun.lock {$package}\n{$line}\n");
    }

    return hash_final($context);
}

it('pins the widget rules to their version', function () {
    expect(widgetRuleSourcesHash())->toBe(
        WIDGET_RULE_SOURCES_HASH,
        'The widget rules changed (the validator, a file it reads, the compile script, the runtime hardening, or the typescript or lucide-react version in bun.lock): bump WidgetRules::VERSION and update the pinned hash (WIDGET_RULE_SOURCES_HASH in this file), so the widgets stored under the old rules are checked again.',
    );
});

it('covers the validator and the runtime hardening', function () {
    expect(widgetRuleSources())
        ->toContain('resources/js/widgets/validator/allowlist.ts', 'resources/js/widgets/validator/global-rules.ts', 'resources/js/widgets/runtime/harden-intrinsics.ts')
        ->not->toContain('resources/js/widgets/validator/validate-widget.test.ts');
});

it('covers every project file the rule sources import', function () {
    $sources = widgetRuleSources();

    foreach ($sources as $path) {
        if (str_ends_with($path, '.json')) {
            continue;
        }

        foreach (widgetRuleImports($path) as $import) {
            expect($sources)->toContain($import);
        }
    }
});

it('covers the typescript and lucide-react versions', function () {
    expect(widgetRulePackages())
        ->toHaveKeys(['lucide-react', 'typescript'])
        ->each->toMatch('/^    "[\w-]+": \["[\w-]+@\d/');
});
