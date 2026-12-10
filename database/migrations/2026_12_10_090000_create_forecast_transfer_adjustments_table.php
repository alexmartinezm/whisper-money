<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A user's correction to a usual transfer between two of their accounts,
     * over a range of months: another figure for the month (zero stops it),
     * or other accounts for it to move between. The pair is the one the
     * transfer's history is on. It never touches a transaction.
     */
    public function up(): void
    {
        Schema::create('forecast_transfer_adjustments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('space_id')->nullable()->index();
            $table->foreignUuid('from_account_id')->constrained('accounts')->cascadeOnDelete();
            $table->foreignUuid('to_account_id')->constrained('accounts')->cascadeOnDelete();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->bigInteger('amount')->nullable();
            $table->foreignUuid('new_from_account_id')->nullable()->constrained('accounts')->cascadeOnDelete();
            $table->foreignUuid('new_to_account_id')->nullable()->constrained('accounts')->cascadeOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'space_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forecast_transfer_adjustments');
    }
};
