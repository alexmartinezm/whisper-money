<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every user sets a row's own share now, so App\Features\TransactionShare no
 * longer exists. Pennant keeps every resolved assignment in the features
 * table, which would otherwise leave rows nothing can ever read again.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('features')
            ->where('name', 'App\Features\TransactionShare')
            ->delete();
    }

    public function down(): void {}
};
