<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The fork's net worth projection card is retired, so `SystemWidget` no
 * longer has its `net-worth-projection` case. `DashboardWidget` casts
 * `system_widget` to that enum, and a placement of the card left behind would
 * throw a ValueError on every load of its dashboard (the page and the
 * dashboard MCP tools alike). Only those placements go: the other widgets of
 * the same dashboard keep their rows and positions.
 *
 * `position` is only an order: a new widget goes after the highest one,
 * removing a widget from the dashboard leaves the same kind of gap, and a
 * reorder numbers them again. So the gap left here needs no renumbering.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('dashboard_widgets')
            ->where('system_widget', 'net-worth-projection')
            ->delete();
    }

    public function down(): void
    {
        // The placements cannot come back: the enum case is gone and nothing could draw them.
    }
};
