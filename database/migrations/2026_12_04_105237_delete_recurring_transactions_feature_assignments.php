<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The fork's own recurring model is retired in favour of upstream's Forecast
 * and the Transactions page's Recurring charges panel, so
 * App\Features\RecurringTransactions no longer exists. Pennant keeps every
 * resolved assignment in the features table, which would otherwise leave rows
 * nothing can ever read again.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('features')
            ->where('name', 'App\Features\RecurringTransactions')
            ->delete();
    }

    public function down(): void
    {
        // The assignments are gone for good; the feature they belonged to no longer exists.
    }
};
