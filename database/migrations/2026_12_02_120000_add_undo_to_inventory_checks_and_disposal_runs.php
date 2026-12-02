<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What it takes to undo a step. A check keeps the record as it stood before
 * and after each confirmation; a pickup run keeps each device's status from
 * before it was marked picked up.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('inventory_checks', 'undo')) {
            Schema::table('inventory_checks', function (Blueprint $table) {
                $table->json('undo')->nullable()->after('details');
            });
        }

        if (! Schema::hasColumn('disposal_run_assets', 'previous_status_id')) {
            Schema::table('disposal_run_assets', function (Blueprint $table) {
                $table->unsignedInteger('previous_status_id')->nullable()->after('picked_up');
            });
        }
    }

    public function down(): void
    {
        Schema::table('inventory_checks', fn (Blueprint $table) => $table->dropColumn('undo'));
        Schema::table('disposal_run_assets', fn (Blueprint $table) => $table->dropColumn('previous_status_id'));
    }
};
