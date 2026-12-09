<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Let one restaurant be moved to push dispatch without moving all of them.
 *
 * `DISPATCH_MODE` is one setting for the whole system, which makes the first
 * switch to push an all-or-nothing bet on a mechanism that has never run on
 * real orders. This column is the alternative: pick one restaurant, watch a
 * day of real deliveries, then widen.
 *
 * Null means "follow the global setting", which is what every existing row
 * gets. That matters more than it looks — a column defaulting to 'board'
 * would silently pin every merchant to the board, and a later change to
 * DISPATCH_MODE would appear to do nothing at all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('merchants', function (Blueprint $table) {
            $table->string('dispatch_mode', 10)->nullable()->after('is_accepting_orders');
        });
    }

    public function down(): void
    {
        Schema::table('merchants', function (Blueprint $table) {
            $table->dropColumn('dispatch_mode');
        });
    }
};
