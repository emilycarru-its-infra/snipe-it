<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('okay_to_pay_flows', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id');
            // Empty when the vendor or number was unknown, and then never matched.
            $table->string('invoice_key', 64)->default('')->index();
            $table->string('flow', 64);
            $table->timestamp('created_at');
            $table->unique(['invoice_id', 'invoice_key']);
        });

        // Only the lease flow existed until now, so everything already
        // handled or claimed belongs to it.
        DB::table('order_invoices')->leftJoin('orders', 'orders.id', '=', 'order_invoices.order_id')
            ->whereNotNull('order_invoices.okp_status')->where('order_invoices.okp_status', '!=', '')
            ->select('order_invoices.id', 'order_invoices.invoice_number', 'orders.supplier_id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $this->keepLease((int) $row->id, $row->supplier_id && trim((string) $row->invoice_number) !== ''
                        ? hash('sha256', $row->supplier_id."\n".mb_strtolower(trim($row->invoice_number))) : '');
                }
            }, 'order_invoices.id', 'id');

        DB::table('okay_to_pay_deliveries')->select('id', 'invoice_id', 'invoice_key')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $this->keepLease((int) $row->invoice_id, (string) $row->invoice_key);
                }
            });
    }

    private function keepLease(int $invoiceId, string $key): void
    {
        DB::table('okay_to_pay_flows')->insertOrIgnore([
            'invoice_id' => $invoiceId,
            'invoice_key' => $key,
            'flow' => 'procurement.okay_to_pay',
            'created_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('okay_to_pay_flows');
    }
};
