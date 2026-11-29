<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When Receiving was told about a recycling or donation pickup, and a
 * fingerprint of the booking it was told, so only a change is sent again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('disposal_runs', 'receiving_notified_at')) {
            return;
        }

        Schema::table('disposal_runs', function (Blueprint $table) {
            $table->dateTime('receiving_notified_at')->nullable()->after('scheduled_window');
            $table->string('receiving_notified_for', 64)->nullable()->after('receiving_notified_at');
        });
    }

    public function down(): void
    {
        Schema::table('disposal_runs', function (Blueprint $table) {
            $table->dropColumn(['receiving_notified_at', 'receiving_notified_for']);
        });
    }
};
