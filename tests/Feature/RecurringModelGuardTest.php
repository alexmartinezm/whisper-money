<?php

use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;

/*
 * Guard for the tables and columns the retired recurring model leaves behind.
 *
 * The fork's own recurring series, runway and net worth projection are gone
 * (upstream's Forecast and the Transactions page's "Recurring charges" panel
 * replace them), but their storage stays until a second PR drops it:
 *
 * - the tables recurring_series and recurring_series_transaction;
 * - user_settings.notify_upcoming_recurring, notify_runway_shortfall,
 *   runway_alerted_low_on and notify_price_changes;
 * - users.bank_aliases.
 *
 * No application code may read or write them again, so that PR can drop them
 * without surprises. This scans the application's source by name and fails on
 * any mention, with its file and line. Migrations, tests and translations are
 * not application code and are not scanned; neither are the client's own test
 * files, nor the files a command generates from the scanned source. Upstream's
 * similarly named code (forecast_recurring_*, RecurringCharge*,
 * ForecastRecurring*) does not contain these names.
 *
 * Delete this file with the PR that drops the tables and columns.
 */

/** Directories of application code, from the repository root. */
const RETIRED_RECURRING_SCANNED_DIRS = [
    'app',
    'bootstrap',
    'routes',
    'config',
    'database/factories',
    'database/seeders',
    'resources/js',
    'resources/views',
];

/**
 * Generated and git-ignored paths under the scanned directories: they repeat
 * the scanned source, and a stale copy on one machine must not fail the guard.
 */
const RETIRED_RECURRING_GENERATED_DIRS = [
    'bootstrap/cache/',
    'bootstrap/ssr/',
    'resources/js/actions/',
    'resources/js/routes/',
    'resources/js/wayfinder/',
];

/**
 * The names watched, case-insensitively and with or without a separator, so
 * recurringSeries, recurring-series and bankAliases count too.
 */
const RETIRED_RECURRING_NAMES = '/recurring[_-]?series|bank[_-]?aliases|notify[_-]?upcoming[_-]?recurring|notify[_-]?runway[_-]?shortfall|runway[_-]?alerted[_-]?low[_-]?on|notify[_-]?price[_-]?changes/i';

/**
 * Lines allowed to name a watched column, each with its reason. Each must
 * still match exactly once, so one left behind fails too.
 *
 * @var list<array{file: string, line: string, reason: string}>
 */
const RETIRED_RECURRING_ALLOWED = [
    [
        'file' => 'app/Models/User.php',
        'line' => "'bank_aliases',",
        'reason' => 'In $hidden: the shared props send the whole user to the browser, and the uncast column would go as a raw JSON string.',
    ],
    [
        'file' => 'app/Models/UserSetting.php',
        'line' => "'notify_upcoming_recurring',",
        'reason' => 'In $hidden: the shared props load the settings row with the user, so the column would reach the browser.',
    ],
    [
        'file' => 'app/Models/UserSetting.php',
        'line' => "'notify_runway_shortfall',",
        'reason' => 'In $hidden, as above.',
    ],
    [
        'file' => 'app/Models/UserSetting.php',
        'line' => "'runway_alerted_low_on',",
        'reason' => 'In $hidden, as above.',
    ],
    [
        'file' => 'app/Models/UserSetting.php',
        'line' => "'notify_price_changes',",
        'reason' => 'In $hidden, as above.',
    ],
];

/**
 * Every line of the scanned source that matches the pattern, with its
 * repository-relative path and line number.
 *
 * @return list<array{file: string, number: int, text: string}>
 */
function retiredRecurringMentions(string $pattern): array
{
    $finder = Finder::create()
        ->files()
        ->in(array_map(fn (string $dir): string => base_path($dir), RETIRED_RECURRING_SCANNED_DIRS))
        ->notName(['*.test.ts', '*.test.tsx'])
        ->sortByName();

    $mentions = [];

    foreach ($finder as $file) {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen(base_path()) + 1));

        if (Str::startsWith($relative, RETIRED_RECURRING_GENERATED_DIRS)) {
            continue;
        }

        foreach (preg_split('/\R/', $file->getContents()) ?: [] as $index => $text) {
            if (preg_match($pattern, $text) === 1) {
                $mentions[] = ['file' => $relative, 'number' => $index + 1, 'text' => trim($text)];
            }
        }
    }

    return $mentions;
}

it('reads the application source it guards', function () {
    // Upstream's similarly named code (the Transactions page's panel, its flag,
    // its forecast_recurring_* tables): finding it proves the scan reads app/,
    // routes/ and resources/js, and that the watched names do not catch it.
    // None of it may come from a generated directory.
    $found = collect(retiredRecurringMentions('/forecast_recurring_|ForecastRecurring|RecurringCharge|recurringCharges|recurring-charges/'));

    expect($found->pluck('file')->filter(fn (string $file): bool => str_starts_with($file, 'app/'))->isNotEmpty())->toBeTrue()
        ->and($found->pluck('file')->filter(fn (string $file): bool => str_starts_with($file, 'routes/'))->isNotEmpty())->toBeTrue()
        ->and($found->pluck('file')->filter(fn (string $file): bool => str_starts_with($file, 'resources/js/'))->isNotEmpty())->toBeTrue()
        ->and($found->pluck('file')->filter(fn (string $file): bool => Str::startsWith($file, RETIRED_RECURRING_GENERATED_DIRS))->all())->toBe([])
        ->and($found->filter(fn (array $mention): bool => preg_match(RETIRED_RECURRING_NAMES, $mention['text']) === 1)->all())->toBe([]);
});

it('finds no application code that reads or writes the retired recurring tables and columns', function () {
    $allowed = collect(RETIRED_RECURRING_ALLOWED);
    $used = [];

    $offending = collect(retiredRecurringMentions(RETIRED_RECURRING_NAMES))
        ->reject(function (array $mention) use ($allowed, &$used): bool {
            $key = $allowed->search(fn (array $entry): bool => $entry['file'] === $mention['file'] && $entry['line'] === $mention['text']);

            if ($key === false) {
                return false;
            }

            $used[$key] = ($used[$key] ?? 0) + 1;

            return true;
        })
        ->map(fn (array $mention): string => "{$mention['file']}:{$mention['number']}: {$mention['text']}")
        ->values()
        ->all();
    ksort($used);

    expect($offending)->toBe([], 'The retired recurring model\'s tables and columns are being read or written again; they are about to be dropped.')
        ->and($used)->toBe(array_fill(0, count(RETIRED_RECURRING_ALLOWED), 1), 'Each allowed line must match exactly once: remove an entry that no longer does.');
});
