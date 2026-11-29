<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A recycling or donation pickup: the devices going, when they go, and which
 * of them actually went. Lease pickups keep their own tables because each of
 * those belongs to a lessor.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('disposal_runs')) {
            Schema::create('disposal_runs', function (Blueprint $table) {
                $table->id();
                $table->string('status', 24)->default('open')->index();
                // Who is collecting, in words: a recycler, a charity.
                $table->string('collector')->nullable();
                $table->string('reference', 64)->nullable();
                $table->date('scheduled_date')->nullable();
                $table->string('scheduled_window', 64)->nullable();
                $table->date('picked_up_at')->nullable();
                $table->unsignedInteger('picked_up_by')->nullable();
                $table->text('notes')->nullable();
                $table->unsignedInteger('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('disposal_run_assets')) {
            Schema::create('disposal_run_assets', function (Blueprint $table) {
                $table->id();
                $table->foreignId('disposal_run_id')->constrained('disposal_runs')->cascadeOnDelete();
                $table->unsignedInteger('asset_id')->index();
                // Null until the run is picked up, then whether this one went.
                $table->boolean('picked_up')->nullable();
                $table->timestamps();
                $table->unique(['disposal_run_id', 'asset_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('disposal_run_assets');
        Schema::dropIfExists('disposal_runs');
    }
};
