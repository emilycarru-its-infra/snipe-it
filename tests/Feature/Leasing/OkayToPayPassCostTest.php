<?php

namespace Tests\Feature\Leasing;

use App\Models\Asset;
use App\Models\Order;
use App\Models\OrderInvoice;
use App\Models\OrderItem;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Services\Leasing\OkayToPay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** What a scheduled pass costs while invoices wait, held, for someone. */
class OkayToPayPassCostTest extends TestCase
{
    /** Queries in one pass over this many held invoices, half of them leases. */
    private function pass(int $count): int
    {
        Mail::fake();
        config([
            'leasing.okp_mode' => 'auto', 'leasing.okp_invoices_from' => '2026-09-01', 'leasing.okp_to' => 'lessor@lessor.test',
            'leasing.okp_lessor' => 'Lessor One', 'leasing.purchase_okp_mode' => 'auto',
            'leasing.purchase_okp_invoices_from' => '2026-09-01', 'leasing.purchase_okp_to' => 'payables@example.test',
            'leasing.internal_domains' => 'example.test', 'ecu.teams.post_card_url' => '',
        ]);
        $lessor = Supplier::firstOrCreate(['name' => 'Lessor One'], ['email' => 'lessor@lessor.test']);
        Asset::factory()->create(['lease_contract_id' => '700100-001', 'lessor_id' => $lessor->id]);
        $vendor = Supplier::factory()->create();
        $po = PurchaseOrder::factory()->create(['supplier_id' => $vendor->id]);

        // Older invoices from the same vendor, which each lookup by number has to pass.
        for ($i = 0; $i < (int) getenv('OKP_PASS_HISTORY'); $i += 500) {
            $orders = collect(range($i, $i + 499))->map(fn ($n) => ['order_number' => 'ORD-OLD-'.$n, 'supplier_id' => $vendor->id, 'status' => 'received']);
            DB::table('orders')->insert($orders->all());
            DB::table('order_invoices')->insert(DB::table('orders')->whereIn('order_number', $orders->pluck('order_number'))->pluck('id')
                ->map(fn ($id) => ['order_id' => $id, 'invoice_number' => 'INV-OLD-'.$id])->all());
        }

        for ($i = 0; $i < $count; $i++) {
            $order = Order::factory()->create([
                'order_number' => 'ORD-COST-'.$i, 'supplier_id' => $vendor->id, 'purchase_order_id' => $po->id, 'status' => 'ordered',
                'quote_total' => 10000, 'quote_confirmed_at' => now(),
            ] + ($i % 2 ? ['funding_account' => 'lease_admin', 'lease_schedule' => '700100-009'] : ['funding_account' => 'purchase_admin']));
            $invoice = OrderInvoice::factory()->create([
                'order_id' => $order->id, 'invoice_number' => 'INV-COST-'.$i, 'invoice_date' => '2026-09-10', 'invoice_type' => 'standard',
                'subtotal' => 100, 'tax_gst' => 5, 'tax_pst' => 0, 'shipping' => 0, 'total' => 105, 'approval_status' => 'pending',
            ]);
            OrderItem::factory()->create([
                'order_id' => $order->id, 'invoice_id' => $invoice->id, 'description' => 'Laptop', 'quantity' => 1, 'unit_cost' => 100,
                'warranty_cost' => 0, 'item_type' => Asset::class, 'item_id' => Asset::factory()->create()->id,
            ]);
            app(OkayToPay::class)->consider($invoice);
        }
        $this->assertSame($count, OrderInvoice::where('okp_status', OkayToPay::HELD)->count());

        DB::flushQueryLog();
        DB::enableQueryLog();
        $start = microtime(true);
        app(OkayToPay::class)->dispatchDue();
        $seconds = microtime(true) - $start;
        $log = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();
        if (getenv('OKP_PASS_COST')) {
            fwrite(STDERR, sprintf("\n%d held of %d invoices: %d queries (%.1f each), %.2fs\n", $count, OrderInvoice::count(), $log->count(), $log->count() / $count, $seconds));
            foreach ($log->countBy()->sortDesc()->take(12) as $sql => $times) {
                fwrite(STDERR, sprintf("%6.1f each  %s\n", $times / $count, mb_substr($sql, 0, 130)));
            }
        }

        return $log->count();
    }

    public function test_a_pass_over_held_invoices_stays_within_its_query_budget(): void
    {
        $count = (int) (getenv('OKP_PASS_COST') ?: 10);

        // About 80 each. A check that reads the same things again goes over.
        $this->assertLessThan(95 * $count, $this->pass($count));
    }
}
