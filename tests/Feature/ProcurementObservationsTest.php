<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Order;
use App\Models\OrderInvoice;
use App\Models\OrderItem;
use App\Models\OrderShipment;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ProcurementObservationsTest extends TestCase
{
    private const FAMILIES = ['purchase-orders', 'orders', 'order-lines', 'order-invoices', 'order-shipments'];

    private function url(string $family): string
    {
        return '/api/v1/workflow-observations/'.$family;
    }

    private function reader(array $fields = []): User
    {
        return User::factory()->create(array_merge(['permissions' => '{"orders.view":"1"}'], $fields));
    }

    public function test_each_collection_requires_the_existing_order_read_permission(): void
    {
        $unprivileged = User::factory()->create();
        foreach (self::FAMILIES as $family) {
            $this->getJson($this->url($family))->assertUnauthorized();
        }
        $this->actingAsForApi($unprivileged);
        foreach (self::FAMILIES as $family) {
            $this->getJson($this->url($family))->assertForbidden();
        }
        $this->actingAsForApi($this->reader());
        foreach (self::FAMILIES as $family) {
            $this->getJson($this->url($family))->assertOk()->assertExactJson(['total' => 0, 'rows' => []]);
        }
    }

    public function test_stored_amounts_nulls_and_parent_links_are_not_formatted_or_expanded(): void
    {
        Mail::fake();
        $person = User::factory()->create(['email' => 'excluded-person@example.test']);
        $supplier = Supplier::factory()->create(['name' => 'Excluded supplier label', 'email' => 'excluded-supplier@example.test']);
        $po = PurchaseOrder::factory()->create(['supplier_id' => $supplier->id, 'budget' => '123456789.1234', 'title' => 'Example & retained budget', 'notes' => 'Kept & PO note', 'created_by' => $person->id]);
        $split = PurchaseOrder::factory()->create();
        $order = Order::factory()->create(['purchase_order_id' => $po->id, 'supplier_id' => $supplier->id, 'created_by' => $person->id, 'order_cost' => '12345.6789', 'notes' => 'Kept order note', 'internal_order_number' => 'EX-INT-1', 'order_cc' => 'excluded-copy@example.test', 'is_planned' => false]);
        $invoice = OrderInvoice::factory()->create(['order_id' => $order->id, 'purchase_order_id' => $split->id, 'subtotal' => '12345.6789', 'tax_gst' => null, 'approval_status' => 'approved', 'approved_by' => $person->id, 'approved_at' => '2026-10-01 12:34:56', 'notes' => 'Kept invoice note']);
        $line = OrderItem::factory()->create(['order_id' => $order->id, 'purchase_order_id' => $split->id, 'invoice_id' => $invoice->id, 'description' => 'Example & retained line', 'unit_cost' => '41.2051', 'warranty_cost' => null, 'quantity' => 3, 'quoted_quantity' => 4]);
        $shipment = OrderShipment::factory()->create(['order_id' => $order->id, 'notes' => 'Kept shipment note']);
        $before = [$po->fresh()->getRawOriginal(), $order->fresh()->getRawOriginal(), $invoice->fresh()->getRawOriginal(), $line->fresh()->getRawOriginal()];
        $this->actingAsForApi($this->reader());
        $responses = [];
        foreach (self::FAMILIES as $family) {
            $responses[$family] = $this->getJson($this->url($family))->assertOk();
            $this->assertTrue($responses[$family]->headers->hasCacheControlDirective('no-store'));
            foreach (['excluded-person@example.test', 'excluded-supplier@example.test', 'Excluded supplier label', 'excluded-copy@example.test'] as $excluded) {
                $this->assertStringNotContainsString($excluded, $responses[$family]->getContent());
            }
            $this->assertArrayNotHasKey('currency', $responses[$family]->json('rows.0'));
            $this->assertArrayNotHasKey('order_cc', $responses[$family]->json('rows.0'));
            $this->assertArrayNotHasKey('order_cc_users', $responses[$family]->json('rows.0'));
        }
        $responses['purchase-orders']->assertJsonPath('rows.0.budget', '123456789.1234')->assertJsonPath('rows.0.title', 'Example & retained budget');
        $responses['orders']->assertJsonPath('rows.0.observed_line_count', '1')->assertJsonPath('rows.0.observed_invoice_count', '1')->assertJsonPath('rows.0.order_cost', '12345.6789')->assertJsonPath('rows.0.purchase_order_id', (string) $po->id)->assertJsonPath('rows.0.supplier_id', (string) $supplier->id)->assertJsonPath('rows.0.is_planned', '0');
        $responses['order-lines']->assertJsonPath('rows.0.purchase_order_id', (string) $split->id)->assertJsonPath('rows.0.invoice_id', (string) $invoice->id)->assertJsonPath('rows.0.unit_cost', '41.2051')->assertJsonPath('rows.0.warranty_cost', null)->assertJsonPath('rows.0.description', 'Example & retained line');
        $responses['order-invoices']->assertJsonPath('rows.0.subtotal', '12345.6789')->assertJsonPath('rows.0.tax_gst', null)->assertJsonPath('rows.0.approval_status', 'approved')->assertJsonPath('rows.0.approved_at', '2026-10-01 12:34:56');
        // A note is stored text, and a person is only the id the import crosswalk maps.
        $responses['purchase-orders']->assertJsonPath('rows.0.notes', 'Kept & PO note')->assertJsonPath('rows.0.created_by', (string) $person->id);
        $responses['orders']->assertJsonPath('rows.0.notes', 'Kept order note')->assertJsonPath('rows.0.created_by', (string) $person->id)->assertJsonPath('rows.0.internal_order_number', 'EX-INT-1')->assertJsonPath('rows.0.eta_request_count', '0');
        $responses['order-lines']->assertJsonPath('rows.0.quoted_quantity', '4')->assertJsonPath('rows.0.replaces_asset_id', null);
        $responses['order-invoices']->assertJsonPath('rows.0.notes', 'Kept invoice note')->assertJsonPath('rows.0.approved_by', (string) $person->id);
        $responses['order-shipments']->assertJsonPath('rows.0.notes', 'Kept shipment note');
        $this->assertSame($before, [$po->fresh()->getRawOriginal(), $order->fresh()->getRawOriginal(), $invoice->fresh()->getRawOriginal(), $line->fresh()->getRawOriginal()]);
        Mail::assertNothingSent();
    }

    public function test_children_require_visible_live_parents_and_preserve_company_scope(): void
    {
        $this->settings->enableMultipleFullCompanySupport();
        $own = Company::factory()->create();
        $other = Company::factory()->create();
        $po = PurchaseOrder::factory()->create(['company_id' => $own->id]);
        $foreign = PurchaseOrder::factory()->create(['company_id' => $other->id]);
        $deleted = PurchaseOrder::factory()->create(['company_id' => $own->id]);
        $deleted->delete();
        $order = Order::factory()->create(['company_id' => $own->id, 'purchase_order_id' => $po->id]);
        $outside = Order::factory()->create(['company_id' => $other->id, 'purchase_order_id' => $foreign->id]);
        $gone = Order::factory()->create(['company_id' => $own->id, 'purchase_order_id' => $po->id]);
        $gone->delete();
        $badParent = Order::factory()->create(['company_id' => $own->id, 'purchase_order_id' => $deleted->id]);
        $crossParent = Order::factory()->create(['company_id' => $own->id, 'purchase_order_id' => $foreign->id]);
        $invoice = OrderInvoice::factory()->create(['order_id' => $order->id, 'purchase_order_id' => $po->id]);
        $line = OrderItem::factory()->create(['order_id' => $order->id, 'purchase_order_id' => $po->id, 'invoice_id' => $invoice->id]);
        foreach ([$outside, $gone, $badParent, $crossParent] as $bad) {
            OrderItem::factory()->create(['order_id' => $bad->id]);
            OrderInvoice::factory()->create(['order_id' => $bad->id]);
        }
        OrderItem::factory()->create(['order_id' => $order->id, 'purchase_order_id' => $foreign->id]);
        OrderInvoice::factory()->create(['order_id' => $order->id, 'purchase_order_id' => $foreign->id]);
        // Orphan children and an invoice from another order are outside the linked scope.
        DB::table('order_items')->insert(['order_id' => 999999, 'description' => 'Example orphan', 'quantity' => 1]);
        $otherInvoice = OrderInvoice::factory()->create(['order_id' => $outside->id]);
        OrderItem::factory()->create(['order_id' => $order->id, 'invoice_id' => $otherInvoice->id]);
        $this->actingAsForApi($this->reader(['company_id' => $own->id]));
        foreach (['purchase-orders' => $po, 'orders' => $order, 'order-lines' => $line, 'order-invoices' => $invoice] as $family => $kept) {
            $this->getJson($this->url($family))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.id', (string) $kept->id);
        }
    }

    public function test_order_coverage_counts_expose_filtered_child_gaps_without_child_details(): void
    {
        $this->settings->enableMultipleFullCompanySupport();
        $own = Company::factory()->create();
        $other = Company::factory()->create();
        $order = Order::factory()->create(['company_id' => $own->id]);
        $foreign = PurchaseOrder::factory()->create(['company_id' => $other->id]);
        OrderItem::factory()->create(['order_id' => $order->id]);
        OrderItem::factory()->create(['order_id' => $order->id, 'purchase_order_id' => $foreign->id]);
        OrderInvoice::factory()->create(['order_id' => $order->id]);
        OrderInvoice::factory()->create(['order_id' => $order->id, 'purchase_order_id' => $foreign->id]);
        $this->actingAsForApi($this->reader(['company_id' => $own->id]));
        $this->getJson($this->url('orders'))->assertOk()->assertJsonPath('rows.0.observed_line_count', '2')->assertJsonPath('rows.0.observed_invoice_count', '2');
        $this->getJson($this->url('order-lines'))->assertOk()->assertJsonPath('total', 1);
        $this->getJson($this->url('order-invoices'))->assertOk()->assertJsonPath('total', 1);
    }

    public function test_shipments_retain_stored_dates_and_links_without_receiving_items(): void
    {
        Mail::fake();
        $order = Order::factory()->create();
        $shipment = OrderShipment::factory()->create(['order_id' => $order->id,
            'tracking_number' => 'EXAMPLE-TRACK', 'tracking_carrier' => 'Example carrier',
            'shipped_date' => '2026-09-01', 'received_date' => null, 'notes' => 'Kept shipment note']);
        $line = OrderItem::factory()->create(['order_id' => $order->id, 'shipment_id' => $shipment->id, 'received_at' => null]);
        $before = [$shipment->fresh()->getRawOriginal(), $line->fresh()->getRawOriginal()];
        $this->actingAsForApi($this->reader());
        $response = $this->getJson($this->url('order-shipments'))->assertOk()->assertExactJson(['total' => 1, 'rows' => [[
            'id' => (string) $shipment->id, 'order_id' => (string) $order->id,
            'tracking_number' => 'EXAMPLE-TRACK', 'tracking_carrier' => 'Example carrier',
            'shipped_date' => '2026-09-01', 'received_date' => null, 'notes' => 'Kept shipment note',
        ]]]);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->getJson($this->url('orders'))->assertOk()->assertJsonPath('rows.0.observed_shipment_count', '1');
        $this->getJson($this->url('order-lines'))->assertOk()->assertJsonPath('rows.0.shipment_id', (string) $shipment->id)->assertJsonPath('rows.0.received_at', null);
        $this->assertSame($before, [$shipment->fresh()->getRawOriginal(), $line->fresh()->getRawOriginal()]);
        Mail::assertNothingSent();
    }

    public function test_shipment_visibility_and_same_order_links_hold_incomplete_orders(): void
    {
        $this->settings->enableMultipleFullCompanySupport();
        $own = Company::factory()->create();
        $other = Company::factory()->create();
        $order = Order::factory()->create(['company_id' => $own->id]);
        $foreign = Order::factory()->create(['company_id' => $other->id]);
        $gone = Order::factory()->create(['company_id' => $own->id]);
        $gone->delete();
        $hiddenPo = PurchaseOrder::factory()->create(['company_id' => $other->id]);
        $badBooking = Order::factory()->create(['company_id' => $own->id, 'purchase_order_id' => $hiddenPo->id]);
        $shipment = OrderShipment::factory()->create(['order_id' => $order->id]);
        $hidden = OrderShipment::factory()->create(['order_id' => $foreign->id]);
        foreach ([$gone, $badBooking] as $parent) {
            OrderShipment::factory()->create(['order_id' => $parent->id]);
        }
        DB::table('order_shipments')->insert(['order_id' => 999999, 'tracking_number' => 'Excluded orphan']);
        $unlinked = OrderItem::factory()->create(['order_id' => $order->id, 'shipment_id' => null]);
        $linked = OrderItem::factory()->create(['order_id' => $order->id, 'shipment_id' => $shipment->id]);
        OrderItem::factory()->create(['order_id' => $order->id, 'shipment_id' => $hidden->id]);
        OrderItem::factory()->create(['order_id' => $order->id, 'shipment_id' => 999999]);
        $otherVisible = Order::factory()->create(['company_id' => $own->id]);
        $crossOrder = OrderShipment::factory()->create(['order_id' => $otherVisible->id]);
        OrderItem::factory()->create(['order_id' => $order->id, 'shipment_id' => $crossOrder->id]);
        $this->actingAsForApi($this->reader(['company_id' => $own->id]));
        $this->getJson($this->url('order-shipments'))->assertOk()->assertJsonPath('total', 2)
            ->assertJsonPath('rows.0.id', (string) $shipment->id)->assertJsonPath('rows.1.id', (string) $crossOrder->id);
        $rows = $this->getJson($this->url('order-lines'))->assertOk()->assertJsonPath('total', 2)->json('rows');
        $this->assertSame([(string) $unlinked->id, (string) $linked->id], array_column($rows, 'id'));
        $this->getJson($this->url('orders'))->assertOk()->assertJsonPath('rows.0.observed_line_count', '5')
            ->assertJsonPath('rows.0.observed_shipment_count', '1');
    }

    public function test_fixed_paging_is_bounded_and_collections_are_read_only(): void
    {
        $first = Order::factory()->create(['order_number' => 'EXAMPLE-Z']);
        $second = Order::factory()->create(['order_number' => 'EXAMPLE-A']);
        $this->actingAsForApi($this->reader());
        $this->getJson($this->url('orders').'?limit=1&offset=1&sort=order_number&order=desc')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('rows.0.id', (string) $second->id);
        $this->getJson($this->url('orders').'?limit=1')->assertOk()->assertJsonPath('rows.0.id', (string) $first->id);
        foreach (self::FAMILIES as $family) {
            foreach (['limit=0', 'limit=101', 'offset=-1', 'offset=50001', 'offset=1.5'] as $bad) {
                $this->getJson($this->url($family).'?'.$bad)->assertUnprocessable();
            }
            $this->getJson($this->url($family).'?offset=50000')->assertOk();
            $this->postJson($this->url($family), [])->assertMethodNotAllowed();
        }
    }
}
