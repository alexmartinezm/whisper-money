<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drops the storage of the fork's own recurring model, retired in favour of
 * upstream's Forecast and the Transactions page's Recurring charges panel:
 * the tables recurring_series_transaction and recurring_series, four columns
 * of user_settings and users.bank_aliases. Nothing has read or written them
 * since the release that removed the model's code.
 *
 * The rows and values dropped here are gone for good. down() rebuilds the
 * structure only, as the nine migrations that created it left it, so that
 * rolling back this migration and the ones before it keeps working. It does
 * not bring any data back.
 *
 * MySQL commits every DDL statement on its own, so a run that fails halfway
 * leaves part of the work done. up() checks what is still there before each
 * step and can simply be run again. down() skips a table or a column that
 * is already there, whole or not: a table is created in one statement and
 * gets its keys in the next ones, so after a down() that stopped between
 * them, drop that table by hand before running it again.
 */
return new class extends Migration
{
    /**
     * The retired columns of user_settings, in the order they sit in the table.
     *
     * @var list<string>
     */
    private const array USER_SETTINGS_COLUMNS = [
        'notify_upcoming_recurring',
        'notify_runway_shortfall',
        'runway_alerted_low_on',
        'notify_price_changes',
    ];

    public function up(): void
    {
        // The child table first: its foreign key points at recurring_series.
        Schema::dropIfExists('recurring_series_transaction');
        Schema::dropIfExists('recurring_series');

        $this->dropColumnsStillThere('user_settings', self::USER_SETTINGS_COLUMNS);
        $this->dropColumnsStillThere('users', ['bank_aliases']);
    }

    public function down(): void
    {
        $this->addColumnsNotThere('users', [
            'bank_aliases' => fn (Blueprint $table) => $table->json('bank_aliases')->nullable()->after('name'),
        ]);

        $this->addColumnsNotThere('user_settings', [
            'notify_upcoming_recurring' => fn (Blueprint $table) => $table->boolean('notify_upcoming_recurring')->default(false)->after('budget_notify_on_over_limit'),
            'notify_runway_shortfall' => fn (Blueprint $table) => $table->boolean('notify_runway_shortfall')->default(false)->after('notify_upcoming_recurring'),
            'runway_alerted_low_on' => fn (Blueprint $table) => $table->date('runway_alerted_low_on')->nullable()->after('notify_runway_shortfall'),
            'notify_price_changes' => fn (Blueprint $table) => $table->boolean('notify_price_changes')->default(false)->after('runway_alerted_low_on'),
        ]);

        if (! Schema::hasTable('recurring_series')) {
            $this->createRecurringSeries();
        }

        if (! Schema::hasTable('recurring_series_transaction')) {
            $this->createRecurringSeriesTransaction();
        }
    }

    /**
     * Drops, in one statement, the columns of the list the table still has.
     *
     * @param  list<string>  $columns
     */
    private function dropColumnsStillThere(string $table, array $columns): void
    {
        $present = array_values(array_filter(
            $columns,
            fn (string $column): bool => Schema::hasColumn($table, $column),
        ));

        if ($present === []) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($present): void {
            $blueprint->dropColumn($present);
        });
    }

    /**
     * Adds the columns the table lacks, one statement each and in the order
     * given: each is placed after one that must already be there.
     *
     * @param  array<string, Closure(Blueprint): mixed>  $columns
     */
    private function addColumnsNotThere(string $table, array $columns): void
    {
        foreach ($columns as $column => $define) {
            if (Schema::hasColumn($table, $column)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($define): void {
                $define($blueprint);
            });
        }
    }

    /**
     * recurring_series as 2026_07_31_090000 created it and 2026_08_01_120000,
     * 2026_08_02_141207, 2026_09_16_130854, 2026_09_16_160711,
     * 2026_09_16_161127 and 2026_09_16_162438 altered it: same columns in the
     * same order, same keys and index names.
     */
    private function createRecurringSeries(): void
    {
        Schema::create('recurring_series', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('space_id');
            $table->string('match_field', 20);
            $table->string('merchant_key', 191);
            $table->string('identity_key', 191)->nullable();
            $table->json('identity_aliases')->nullable();
            $table->uuid('merged_into_id')->nullable();
            $table->string('display_name');
            $table->string('cadence', 20);
            $table->unsignedSmallInteger('interval_days');
            $table->unsignedTinyInteger('anchor_day')->nullable();
            $table->bigInteger('expected_amount');
            $table->bigInteger('recent_amount')->nullable();
            $table->bigInteger('price_alerted_amount')->nullable();
            $table->boolean('amount_is_variable')->default(false);
            $table->char('currency_code', 3);
            $table->foreignUuid('account_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('direction', 10);
            $table->date('first_occurred_on');
            $table->date('last_occurred_on');
            $table->date('next_expected_on');
            $table->unsignedInteger('occurrence_count');
            $table->string('status', 20);
            $table->string('user_state', 20)->default('detected');
            $table->timestamps();
            $table->softDeletes();
            $table->date('last_reminded_on')->nullable();

            $table->unique(
                ['user_id', 'space_id', 'match_field', 'merchant_key', 'direction', 'currency_code', 'account_id', 'deleted_at'],
                'recurring_series_identity_unique',
            );
            $table->index(['user_id', 'status', 'next_expected_on'], 'recurring_series_upcoming');
            $table->index('space_id');
            // Last, as the migration that added it ran last: after the
            // primary and the unique keys, MySQL lists a table's indexes in
            // the order they were created.
            $table->foreign('merged_into_id')->references('id')->on('recurring_series')->nullOnDelete();
        });
    }

    /**
     * recurring_series_transaction as 2026_07_31_090000 created it.
     */
    private function createRecurringSeriesTransaction(): void
    {
        Schema::create('recurring_series_transaction', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('recurring_series_id')->constrained('recurring_series')->cascadeOnDelete();
            $table->foreignUuid('transaction_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique('transaction_id');
        });
    }
};
