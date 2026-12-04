<?php

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * The migration that drops the storage of the fork's retired recurring model:
 * the tables recurring_series_transaction and recurring_series, four columns
 * of user_settings and users.bank_aliases.
 *
 * DDL commits implicitly in MySQL, outside RefreshDatabase's transaction, so
 * nothing here is rolled back for us: rows are written by hand, with no
 * factory and no model event behind them, and afterEach() puts the dropped
 * shape back and deletes them, even when a test fails halfway.
 */

/** The migrations that built the storage, in the order they ran. */
const RETIRED_RECURRING_STORAGE_MIGRATIONS = [
    '2026_07_31_090000_create_recurring_series_tables.php',
    '2026_08_01_120000_add_recurring_forecast_and_reminders.php',
    '2026_08_02_130132_add_runway_shortfall_alerts_to_user_settings.php',
    '2026_08_02_141207_add_price_change_alerts.php',
    '2026_09_16_130854_add_stable_identity_to_recurring_series_table.php',
    '2026_09_16_160711_add_merged_into_to_recurring_series_table.php',
    '2026_09_16_161127_add_anchor_day_to_recurring_series_table.php',
    '2026_09_16_162438_add_recent_amount_to_recurring_series_table.php',
    '2026_09_17_090306_add_bank_aliases_to_users_table.php',
];

/** Everything the migration drops: tables by name, columns as table.column. */
const RETIRED_RECURRING_STORAGE = [
    'recurring_series_transaction',
    'recurring_series',
    'user_settings.notify_upcoming_recurring',
    'user_settings.notify_runway_shortfall',
    'user_settings.runway_alerted_low_on',
    'user_settings.notify_price_changes',
    'users.bank_aliases',
];

const RETIRED_RECURRING_TEST_EMAIL_DOMAIN = '@retired-recurring-storage.test';

function dropRetiredRecurringStorageMigration(): object
{
    return require database_path('migrations/2026_12_04_135252_drop_retired_recurring_model_tables_and_columns.php');
}

/**
 * The tables and columns of RETIRED_RECURRING_STORAGE the database still has.
 *
 * @return list<string>
 */
function retiredRecurringStorageLeft(): array
{
    return array_values(array_filter(RETIRED_RECURRING_STORAGE, function (string $name): bool {
        [$table, $column] = [...explode('.', $name), null];

        return $column === null ? Schema::hasTable($table) : Schema::hasColumn($table, $column);
    }));
}

function retiredRecurringCreateStatement(string $table): string
{
    return DB::selectOne("show create table `{$table}`")->{'Create Table'};
}

/**
 * The lines of a table's definition in a fixed order: the same columns, keys
 * and constraints give the same list, wherever each column sits.
 *
 * @return list<string>
 */
function retiredRecurringDefinitionLines(string $table): array
{
    return collect(explode("\n", retiredRecurringCreateStatement($table)))->sort()->values()->all();
}

/**
 * A user and their settings row, written by hand, with a value in every
 * retired column and unusual values in the ones that stay.
 */
function insertRetiredRecurringStorageUser(): string
{
    $userId = (string) Str::uuid();

    DB::table('users')->insert([
        'id' => $userId,
        'name' => 'Storage Keeper',
        'bank_aliases' => json_encode(['KEEPER S']),
        'email' => $userId.RETIRED_RECURRING_TEST_EMAIL_DOMAIN,
        'currency_code' => 'CHF',
        'timezone' => 'Europe/Madrid',
        'password' => 'not-a-real-hash',
        'created_at' => '2026-10-01 08:00:00',
        'updated_at' => '2026-11-02 09:30:00',
    ]);

    DB::table('user_settings')->insert([
        'id' => (string) Str::uuid(),
        'user_id' => $userId,
        'chart_color_scheme' => 'neutral',
        'budget_notify_on_over_limit' => false,
        'notify_upcoming_recurring' => true,
        'notify_runway_shortfall' => true,
        'runway_alerted_low_on' => '2026-12-01',
        'notify_price_changes' => true,
        'notify_on_inactive_no_bank' => false,
        'forecast_notify_email' => false,
        'created_at' => '2026-10-01 08:00:00',
        'updated_at' => '2026-11-02 09:30:00',
    ]);

    return $userId;
}

function insertRetiredRecurringStorageSeries(string $userId): void
{
    DB::table('recurring_series')->insert([
        'id' => (string) Str::uuid(),
        'user_id' => $userId,
        'space_id' => (string) Str::uuid(),
        'match_field' => 'creditor_name',
        'merchant_key' => 'acme streaming',
        'display_name' => 'Acme Streaming',
        'cadence' => 'monthly',
        'interval_days' => 30,
        'expected_amount' => -1299,
        'currency_code' => 'EUR',
        'direction' => 'expense',
        'first_occurred_on' => '2026-08-21',
        'last_occurred_on' => '2026-11-21',
        'next_expected_on' => '2026-12-21',
        'occurrence_count' => 4,
        'status' => 'active',
    ]);
}

/**
 * @return array<string, mixed>
 */
function retiredRecurringStorageRow(string $table, string $column, string $userId): array
{
    return (array) DB::table($table)->where($column, $userId)->sole();
}

afterEach(function () {
    try {
        dropRetiredRecurringStorageMigration()->up();
    } finally {
        DB::table('users')->where('email', 'like', '%'.RETIRED_RECURRING_TEST_EMAIL_DOMAIN)->delete();
    }
});

it('has dropped the retired tables and columns in a migrated database', function () {
    expect(retiredRecurringStorageLeft())->toBe([])
        ->and(Schema::hasColumn('users', 'name'))->toBeTrue()
        ->and(Schema::hasColumn('user_settings', 'chart_color_scheme'))->toBeTrue();
});

it('drops the tables and the columns, rows included, and keeps every other value', function () {
    $migration = dropRetiredRecurringStorageMigration();
    $migration->down();
    expect(retiredRecurringStorageLeft())->toBe(RETIRED_RECURRING_STORAGE);

    $userId = insertRetiredRecurringStorageUser();
    insertRetiredRecurringStorageSeries($userId);
    $userBefore = retiredRecurringStorageRow('users', 'id', $userId);
    $settingsBefore = retiredRecurringStorageRow('user_settings', 'user_id', $userId);

    $migration->up();

    expect(retiredRecurringStorageLeft())->toBe([])
        ->and(retiredRecurringStorageRow('users', 'id', $userId))
        ->toBe(Arr::except($userBefore, ['bank_aliases']))
        ->and(retiredRecurringStorageRow('user_settings', 'user_id', $userId))
        ->toBe(Arr::except($settingsBefore, [
            'notify_upcoming_recurring',
            'notify_runway_shortfall',
            'runway_alerted_low_on',
            'notify_price_changes',
        ]))
        ->and($settingsBefore['chart_color_scheme'])->toBe('neutral')
        ->and($userBefore['currency_code'])->toBe('CHF');
});

it('brings the structure back on the way down, never the data', function () {
    $migration = dropRetiredRecurringStorageMigration();
    $migration->down();
    $userId = insertRetiredRecurringStorageUser();
    insertRetiredRecurringStorageSeries($userId);

    $migration->up();
    $migration->down();

    expect(retiredRecurringStorageLeft())->toBe(RETIRED_RECURRING_STORAGE)
        ->and(DB::table('recurring_series')->count())->toBe(0)
        ->and(DB::table('recurring_series_transaction')->count())->toBe(0)
        ->and(retiredRecurringStorageRow('users', 'id', $userId)['bank_aliases'])->toBeNull()
        ->and(Arr::only(retiredRecurringStorageRow('user_settings', 'user_id', $userId), [
            'notify_upcoming_recurring',
            'notify_runway_shortfall',
            'runway_alerted_low_on',
            'notify_price_changes',
            'chart_color_scheme',
        ]))->toBe([
            'chart_color_scheme' => 'neutral',
            'notify_upcoming_recurring' => 0,
            'notify_runway_shortfall' => 0,
            'runway_alerted_low_on' => null,
            'notify_price_changes' => 0,
        ]);
});

it('rebuilds on the way down the structure the nine migrations built', function () {
    $migration = dropRetiredRecurringStorageMigration();
    $migration->down();

    $rebuilt = [
        'recurring_series' => retiredRecurringCreateStatement('recurring_series'),
        'recurring_series_transaction' => retiredRecurringCreateStatement('recurring_series_transaction'),
        'users' => retiredRecurringCreateStatement('users'),
        'user_settings' => retiredRecurringDefinitionLines('user_settings'),
    ];
    $settingsColumns = Schema::getColumnListing('user_settings');

    // The reference: the storage dropped, then built again by the migrations
    // that built it the first time.
    $migration->up();

    foreach (RETIRED_RECURRING_STORAGE_MIGRATIONS as $file) {
        (require database_path("migrations/{$file}"))->up();
    }

    expect(retiredRecurringStorageLeft())->toBe(RETIRED_RECURRING_STORAGE)
        ->and($rebuilt['recurring_series'])->toBe(retiredRecurringCreateStatement('recurring_series'))
        ->and($rebuilt['recurring_series_transaction'])->toBe(retiredRecurringCreateStatement('recurring_series_transaction'))
        ->and($rebuilt['users'])->toBe(retiredRecurringCreateStatement('users'))
        // Run today, those migrations append their columns to user_settings,
        // after the ones later migrations added. The definitions must match
        // all the same; the place the columns had is pinned below.
        ->and($rebuilt['user_settings'])->toBe(retiredRecurringDefinitionLines('user_settings'))
        ->and(array_slice($settingsColumns, array_search('budget_notify_on_over_limit', $settingsColumns, true), 5))->toBe([
            'budget_notify_on_over_limit',
            'notify_upcoming_recurring',
            'notify_runway_shortfall',
            'runway_alerted_low_on',
            'notify_price_changes',
        ]);
});

it('leaves the migrations before it able to roll back', function () {
    dropRetiredRecurringStorageMigration()->down();

    foreach (array_reverse(RETIRED_RECURRING_STORAGE_MIGRATIONS) as $file) {
        (require database_path("migrations/{$file}"))->down();
    }

    expect(retiredRecurringStorageLeft())->toBe([]);
});

it('finishes a run that stopped halfway, and can run again once done', function () {
    $migration = dropRetiredRecurringStorageMigration();
    $migration->down();
    $userId = insertRetiredRecurringStorageUser();
    $userBefore = retiredRecurringStorageRow('users', 'id', $userId);

    // What a failure after the first statements would leave behind.
    Schema::drop('recurring_series_transaction');
    Schema::dropColumns('user_settings', ['notify_runway_shortfall']);

    $migration->up();
    $migration->up();

    expect(retiredRecurringStorageLeft())->toBe([])
        ->and(retiredRecurringStorageRow('users', 'id', $userId))->toBe(Arr::except($userBefore, ['bank_aliases']));
});

it('skips on the way down what is already there', function () {
    $migration = dropRetiredRecurringStorageMigration();
    $migration->down();
    $migration->up();

    // What a rollback that stopped halfway would leave behind.
    Schema::table('users', fn ($table) => $table->json('bank_aliases')->nullable()->after('name'));
    Schema::table('user_settings', fn ($table) => $table->boolean('notify_upcoming_recurring')->default(false)->after('budget_notify_on_over_limit'));

    $migration->down();
    $migration->down();

    expect(retiredRecurringStorageLeft())->toBe(RETIRED_RECURRING_STORAGE);
});
