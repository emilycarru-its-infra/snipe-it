<?php

use App\Services\Leasing\OkayToPayFlowEvidence;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL commits each schema change, so a run that stopped part way
        // has to be able to carry on.
        if (! Schema::hasTable('okay_to_pay_flows')) {
            Schema::create('okay_to_pay_flows', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('invoice_id');
                // Empty when the vendor or number was unknown, and then never matched.
                $table->string('invoice_key', 64)->default('')->index();
                $table->string('flow', 64);
                // Who pays a lease. 0 on a lease means unknown and matches no
                // one; a purchase has no lessor. Not null, because a unique
                // key treats every null as different.
                $table->unsignedBigInteger('lessor_id')->default(0);
                $table->timestamp('created_at');
                $table->unique(['invoice_id', 'invoice_key', 'flow', 'lessor_id'], 'okp_flows_unique');
            });
        }

        // Every vendor and number an invoice has had, kept as it changes,
        // whether or not anything had handled it.
        if (! Schema::hasTable('okay_to_pay_identities')) {
            Schema::create('okay_to_pay_identities', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('invoice_id');
                $table->string('invoice_key', 64)->index();
                $table->timestamp('created_at');
                $table->unique(['invoice_id', 'invoice_key']);
            });
        }

        // One row that every claim locks before it looks for earlier ones.
        if (! Schema::hasTable('okay_to_pay_locks')) {
            Schema::create('okay_to_pay_locks', fn (Blueprint $table) => $table->string('name', 32)->primary());
        }
        DB::table('okay_to_pay_locks')->insertOrIgnore(['name' => 'claims']);

        // Null means claimed by a build that did not save who it was for.
        if (! Schema::hasColumn('okay_to_pay_deliveries', 'flow')) {
            Schema::table('okay_to_pay_deliveries', fn (Blueprint $table) => $table->string('flow', 64)->nullable());
        }
        if (! Schema::hasColumn('okay_to_pay_deliveries', 'lessor_id')) {
            Schema::table('okay_to_pay_deliveries', fn (Blueprint $table) => $table->unsignedBigInteger('lessor_id')->nullable());
        }

        app(OkayToPayFlowEvidence::class)->backfill();
    }

    public function down(): void
    {
        Schema::table('okay_to_pay_deliveries', fn (Blueprint $table) => $table->dropColumn(['flow', 'lessor_id']));
        Schema::dropIfExists('okay_to_pay_locks');
        Schema::dropIfExists('okay_to_pay_identities');
        Schema::dropIfExists('okay_to_pay_flows');
    }
};
