<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Physical inventory checks: one row per device somebody has to go and look
 * at. A storage check belongs to a named round and is done once its location
 * and its status have both been confirmed. A display check is reported by
 * the display sync when only a look at the desk can say which monitor it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_checks')) {
            return;
        }

        Schema::create('inventory_checks', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16)->index();
            $table->string('round', 100)->nullable();
            $table->unsignedInteger('asset_id')->nullable()->index();
            // The value that was confirmed, kept beside who confirmed it.
            $table->unsignedInteger('location_id')->nullable();
            $table->dateTime('location_confirmed_at')->nullable();
            $table->unsignedInteger('location_confirmed_by')->nullable();
            $table->unsignedInteger('status_id')->nullable();
            $table->dateTime('status_confirmed_at')->nullable();
            $table->unsignedInteger('status_confirmed_by')->nullable();
            // Display checks: the serial the computer reports, and the rest
            // of what the sync said about it.
            $table->string('serial', 191)->nullable()->unique();
            $table->json('details')->nullable();
            $table->dateTime('last_reported_at')->nullable();
            $table->text('notes')->nullable();
            $table->dateTime('completed_at')->nullable()->index();
            $table->unsignedInteger('completed_by')->nullable();
            $table->timestamps();
            $table->unique(['round', 'asset_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_checks');
    }
};
