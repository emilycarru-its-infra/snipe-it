<?php

namespace Tests\Feature\Store;

use App\Mail\StoreOrderStatusMail;
use App\Mail\StoreVendorOrderMail;
use App\Models\AssetModel;
use App\Models\CatalogItem;
use App\Models\ProcurementSetting;
use App\Models\PurchaseOrder;
use App\Models\StoreApprover;
use App\Models\StoreOrder;
use App\Models\StoreOrderItem;
use App\Models\Supplier;
use App\Models\User;
use App\Services\StoreVendorOrderDispatch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * The approval queue over the API. The web queue is one door onto these
 * decisions and this is the other — a script, a scheduled job or an agent
 * answering "what is waiting, and for how much" without driving a browser
 * session, and deciding without clicking eighteen buttons.
 */
class StoreOrdersApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ProcurementSetting::put('lease_open_schedules', json_encode([
            ['schedule' => '100000-009', 'type' => 'return', 'scope' => 'admin', 'ordering_until' => '2100-12-31', 'confirmed_at' => '2020-01-01'],
            ['schedule' => '100000-010', 'type' => 'own', 'scope' => 'curriculum', 'ordering_until' => '2100-12-31', 'confirmed_at' => '2020-01-01'],
            ['schedule' => '100000-007', 'type' => 'return', 'scope' => 'admin', 'ordering_until' => '2100-12-31', 'confirmed_at' => '2020-01-01'],
        ]));
    }

    private function procurement(): User
    {
        return User::factory()->superuser()->create();
    }

    /** The vendor an order request actually reaches. */
    private function supplier(): Supplier
    {
        return Supplier::firstOrCreate(
            ['name' => 'CDW Canada Inc'],
            ['order_emails' => 'rep1@cdw.ca,rep2@cdw.ca']
        );
    }

    /**
     * A pending order. It carries a purchase order unless told not to, since
     * an order without one is held back from the vendor.
     */
    private function orderFor(User $requester, float $unitCost = 2100.00, bool $withPurchaseOrder = true): StoreOrder
    {
        $item = CatalogItem::create([
            'name' => 'MacBook Air | 13" | M5 | 16GB | 1TB | Silver',
            'family' => 'MacBook Air',
            'category' => 'Laptops',
            'product_type' => 'standard',
            'vendor_sku' => '9094662',
            'unit_cost' => $unitCost,
            'price_type' => 'quoted',
            'model_id' => AssetModel::factory()->create()->getKey(),
            'supplier_id' => $this->supplier()->id,
            'show_in_store' => 1,
        ]);

        $order = StoreOrder::create([
            'user_id' => $requester->id,
            'status' => 'pending',
            'program' => 'faculty',
            'purchase_order_id' => $withPurchaseOrder ? PurchaseOrder::factory()->create()->id : null,
        ]);

        StoreOrderItem::create([
            'store_order_id' => $order->id,
            'catalog_item_id' => $item->id,
            'description' => $item->name,
            'quantity' => 1,
            'unit_cost' => $unitCost,
        ]);

        return $order->load('items');
    }

    public function test_the_queue_is_readable_over_the_api()
    {
        $requester = User::factory()->create();
        $this->orderFor($requester);

        Passport::actingAs($this->procurement());

        $response = $this->getJson(route('api.store-orders.index', ['status' => 'pending']))
            ->assertOk();

        $this->assertSame(1, $response->json('total'));

        $row = $response->json('rows.0');
        $this->assertSame('pending', $row['status']);
        // JSON encodes 2100.0 as 2100, so compare the value not its type.
        $this->assertSame(2100.0, (float) $row['total']);
        $this->assertSame($requester->email, $row['requester']['email']);
        // No account yet, so it cannot be sent to the vendor.
        $this->assertFalse($row['ready_for_vendor']);
        $this->assertCount(1, $row['items']);
    }

    public function test_an_order_can_be_approved_over_the_api()
    {
        Mail::fake();

        $order = $this->orderFor(User::factory()->create());

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.decide', $order->id), [
            'decision' => 'approved',
            'funding_account' => 'purchase_admin',
        ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            // With an account there is nothing left to wait for, so approval
            // is also the send.
            ->assertJsonPath('payload.status', 'ordered')
            ->assertJsonPath('payload.vendor_send.sent', true);

        $this->assertSame('purchase_admin', $order->fresh()->funding_account);
        $this->assertNotNull($order->fresh()->decided_at);
        $this->assertNotNull($order->fresh()->vendor_sent_at);
        Mail::assertSent(StoreVendorOrderMail::class, fn ($mail) => $mail->hasTo('rep1@cdw.ca'));
    }

    public function test_approval_records_the_gl_it_was_given()
    {
        Mail::fake();

        $order = $this->orderFor(User::factory()->create());
        $order->update(['gl_code' => 'requester-gl']);

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.decide', $order->id), [
            'decision' => 'approved',
            'funding_account' => 'purchase_admin',
            'gl_code' => ' 10-00-000000-0000 Service desk ',
        ])->assertOk()->assertJsonPath('payload.gl_code', '10-00-000000-0000 Service desk');
    }

    public function test_a_blank_gl_keeps_the_requesters()
    {
        Mail::fake();

        $order = $this->orderFor(User::factory()->create());
        $order->update(['gl_code' => 'requester-gl']);

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.decide', $order->id), [
            'decision' => 'approved',
            'funding_account' => 'purchase_admin',
            'gl_code' => '',
        ])->assertOk();

        $this->assertSame('requester-gl', $order->fresh()->gl_code);
    }

    public function test_an_approver_who_cannot_place_orders_leaves_the_send()
    {
        Mail::fake();

        $order = $this->orderFor(User::factory()->create());
        $approver = User::factory()->create();
        StoreApprover::create(['user_id' => $approver->id]);

        Passport::actingAs($approver);

        $this->postJson(route('api.store-orders.decide', $order->id), [
            'decision' => 'approved',
            'funding_account' => 'purchase_admin',
        ])->assertOk()->assertJsonPath('payload.status', 'approved');

        Mail::assertNotSent(StoreVendorOrderMail::class);
    }

    public function test_an_approval_without_an_account_waits_for_one()
    {
        Mail::fake();

        $order = $this->orderFor(User::factory()->create());

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.decide', $order->id), ['decision' => 'approved'])
            ->assertOk()
            ->assertJsonPath('payload.status', 'approved')
            ->assertJsonPath('payload.vendor_send', null);

        Mail::assertNotSent(StoreVendorOrderMail::class);
        $this->assertNull($order->fresh()->vendor_sent_at);
    }

    public function test_a_lease_account_keeps_the_schedule_it_was_decided_with()
    {
        Mail::fake();

        $order = $this->orderFor(User::factory()->create());

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.decide', $order->id), [
            'decision' => 'approved',
            'funding_account' => 'lease_admin',
            'lease_schedule' => '100000-007',
        ])->assertOk();

        // The stored accounts are lease_admin and lease_curriculum, so the
        // old comparison against the bare string 'lease' dropped the
        // schedule and left every lease order unable to reach the vendor.
        $fresh = $order->fresh();
        $this->assertSame('100000-007', $fresh->lease_schedule);
        $this->assertTrue($fresh->readyForVendor());
    }

    public function test_an_approval_on_a_lease_account_finds_its_schedule()
    {
        Mail::fake();
        Carbon::setTestNow('2026-08-24');

        $order = $this->orderFor(User::factory()->create());

        Passport::actingAs($this->procurement());

        // No schedule named: approving on the admin lease account must pick
        // the open lease-to-return, as the funding step does, so the order
        // can go to the vendor straight away.
        $this->postJson(route('api.store-orders.decide', $order->id), [
            'decision' => 'approved',
            'funding_account' => 'lease_admin',
        ])->assertOk();

        $fresh = $order->fresh();
        $this->assertSame('100000-009', $fresh->lease_schedule);
        $this->assertTrue($fresh->readyForVendor());
    }

    public function test_a_purchase_account_carries_no_schedule()
    {
        Mail::fake();

        $order = $this->orderFor(User::factory()->create());

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.decide', $order->id), [
            'decision' => 'approved',
            'funding_account' => 'purchase_admin',
            'lease_schedule' => '100000-007',
        ])->assertOk();

        $this->assertNull($order->fresh()->lease_schedule);
        $this->assertTrue($order->fresh()->readyForVendor());
    }

    public function test_a_decided_order_is_not_decided_twice()
    {
        Mail::fake();

        $order = $this->orderFor(User::factory()->create());
        $order->update(['status' => 'approved']);

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.decide', $order->id), ['decision' => 'declined'])
            ->assertStatus(422);

        $this->assertSame('approved', $order->fresh()->status);
    }

    public function test_approved_orders_can_draw_on_an_existing_purchase_order()
    {
        Mail::fake();

        $purchaseOrder = PurchaseOrder::factory()->create([
            'po_number' => 'P0099100',
            'fiscal_year' => 'FY2026-27',
            'budget' => 178640.00,
        ]);

        $first = $this->orderFor(User::factory()->create());
        $second = $this->orderFor(User::factory()->create(), 2700.00);
        StoreOrder::whereIn('id', [$first->id, $second->id])->update(['status' => 'approved']);

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.attach'), [
            'orders' => [$first->id, $second->id],
            'purchase_order_id' => $purchaseOrder->id,
        ])
            ->assertOk()
            ->assertJsonPath('payload.attached', 2)
            ->assertJsonPath('payload.requested_total', fn ($total) => (float) $total === 4800.0);

        $this->assertSame($purchaseOrder->id, $first->fresh()->purchase_order_id);

        // The request is reported beside committed spend, never inside it —
        // a device funded twice is the failure this linkage exists to end.
        $this->assertSame(0.0, round($purchaseOrder->fresh()->committedTotal(), 2));
    }

    public function test_a_pending_order_cannot_be_attached_to_a_purchase_order()
    {
        $purchaseOrder = PurchaseOrder::factory()->create(['po_number' => 'P0099101']);
        $order = $this->orderFor(User::factory()->create(), withPurchaseOrder: false);

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.attach'), [
            'orders' => [$order->id],
            'purchase_order_id' => $purchaseOrder->id,
        ])->assertStatus(422);

        $this->assertNull($order->fresh()->purchase_order_id);
    }

    public function test_the_account_can_be_set_after_approval()
    {
        Mail::fake();

        $order = $this->orderFor(User::factory()->create());
        $order->update(['status' => 'approved']);

        Passport::actingAs($this->procurement());

        // The common case: approved first, account settled later, because the
        // schedule rolls over between the decision and the batch.
        $this->postJson(route('api.store-orders.funding', $order->id), [
            'funding_account' => 'lease_admin',
            'lease_schedule' => '100000-007',
        ])->assertOk();

        $fresh = $order->fresh();
        $this->assertSame('lease_admin', $fresh->funding_account);
        $this->assertSame('100000-007', $fresh->lease_schedule);
        // The account was all it was waiting on, so it went.
        $this->assertSame('ordered', $fresh->status);
        $this->assertNotNull($fresh->vendor_sent_at);
        Mail::assertSent(StoreVendorOrderMail::class, 1);
    }

    public function test_the_schedule_defaults_from_the_account()
    {
        Carbon::setTestNow('2026-08-24');

        $order = $this->orderFor(User::factory()->create());
        $order->update(['status' => 'approved']);

        Passport::actingAs($this->procurement());

        // No schedule named: the account says admin, so it rides the open
        // four-year lease-to-return.
        $this->postJson(route('api.store-orders.funding', $order->id), [
            'funding_account' => 'lease_admin',
        ])->assertOk();

        $this->assertSame('100000-009', $order->fresh()->lease_schedule);
        $this->assertTrue($order->fresh()->readyForVendor());
    }

    public function test_an_explicit_schedule_still_wins()
    {
        Carbon::setTestNow('2026-08-24');

        $order = $this->orderFor(User::factory()->create());
        $order->update(['status' => 'approved']);

        Passport::actingAs($this->procurement());

        // A correction onto an earlier schedule must remain possible.
        $this->postJson(route('api.store-orders.funding', $order->id), [
            'funding_account' => 'lease_admin',
            'lease_schedule' => '100000-007',
        ])->assertOk();

        $this->assertSame('100000-007', $order->fresh()->lease_schedule);
    }

    public function test_a_csi_account_never_lands_without_a_schedule()
    {
        $order = $this->orderFor(User::factory()->create());
        $order->update(['status' => 'approved']);

        Passport::actingAs($this->procurement());

        // With the cadence in place a CSI account always derives one, so
        // the refusal is reachable only when the derivation yields nothing.
        Carbon::setTestNow('2026-08-24');

        $this->postJson(route('api.store-orders.funding', $order->id), [
            'funding_account' => 'lease_curriculum',
        ])->assertOk();

        $this->assertSame('100000-010', $order->fresh()->lease_schedule);
    }

    public function test_a_test_send_reaches_only_the_caller_and_changes_nothing()
    {
        Mail::fake();

        $first = $this->orderFor(User::factory()->create());
        $second = $this->orderFor(User::factory()->create(), 2700.00);
        StoreOrder::whereIn('id', [$first->id, $second->id])->update(['status' => 'approved']);

        $actor = $this->procurement();
        Passport::actingAs($actor);

        $this->postJson(route('api.store-orders.send-vendor'), [
            'orders' => [$first->id, $second->id],
            'test' => true,
        ])
            ->assertOk()
            ->assertJsonPath('payload.test', true)
            ->assertJsonPath('payload.count', 2);

        Mail::assertSent(StoreVendorOrderMail::class, fn ($mail) => $mail->hasTo($actor->email));

        // A test is for reading the layout: nothing moves.
        $this->assertSame('approved', $first->fresh()->status);
        $this->assertNull($first->fresh()->vendor_sent_at);
    }

    public function test_orders_go_to_the_vendor_as_one_request()
    {
        Mail::fake();

        $first = $this->orderFor(User::factory()->create());
        $second = $this->orderFor(User::factory()->create(), 2700.00);
        StoreOrder::whereIn('id', [$first->id, $second->id])
            ->update(['status' => 'approved', 'funding_account' => 'purchase_admin']);

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.send-vendor'), [
            'orders' => [$first->id, $second->id],
        ])->assertOk();

        // Several orders, ONE request to the vendor — that is what their desk
        // keys. The requesters are told separately, so the total mail count
        // is legitimately higher; what matters is that the vendor gets one.
        Mail::assertSent(StoreVendorOrderMail::class, 1);
        Mail::assertSent(StoreVendorOrderMail::class, fn ($mail) => $mail->hasTo('rep1@cdw.ca'));

        foreach ([$first, $second] as $order) {
            $this->assertSame('ordered', $order->fresh()->status);
            $this->assertNotNull($order->fresh()->vendor_sent_at);
        }
    }

    public function test_a_real_send_is_refused_without_an_account()
    {
        Mail::fake();

        $order = $this->orderFor(User::factory()->create());
        $order->update(['status' => 'approved']);

        Passport::actingAs($this->procurement());

        // CDW places each line against a blanket PO and cannot pick which.
        $this->postJson(route('api.store-orders.send-vendor'), ['orders' => [$order->id]])
            ->assertStatus(422);

        Mail::assertNothingSent();
        $this->assertSame('approved', $order->fresh()->status);
    }

    public function test_the_queue_is_not_open_to_everyone()
    {
        $this->orderFor(User::factory()->create());

        Passport::actingAs(User::factory()->create());

        $this->getJson(route('api.store-orders.index'))->assertForbidden();
    }

    public function test_a_quote_can_be_recorded_and_confirmed_over_the_api()
    {
        $order = $this->orderFor(User::factory()->create());
        $order->update(['status' => 'ordered', 'vendor_sent_at' => now()]);

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.quote', $order->id), ['quote_number' => 'Q-1', 'quote_total' => 279.78])
            ->assertOk()
            ->assertJsonPath('payload.quote_number', 'Q-1')
            ->assertJsonPath('payload.display_status', 'quoted');

        $this->assertNotNull($order->fresh()->quote_received_at);
        $this->assertNull($order->fresh()->confirmed_at);

        $this->postJson(route('api.store-orders.quote', $order->id), ['confirm' => true])
            ->assertOk()
            ->assertJsonPath('payload.display_status', 'ordered');

        $this->assertNotNull($order->fresh()->confirmed_at);
    }

    public function test_no_quote_before_the_request_has_gone_out()
    {
        $order = $this->orderFor(User::factory()->create());
        $order->update(['status' => 'approved']);

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.quote', $order->id), ['quote_number' => 'Q-1'])
            ->assertStatus(422);

        $this->assertNull($order->fresh()->quote_number);
    }

    /**
     * The storefront's submit over the API: the order lands pending, priced
     * from the catalog, as the caller — the same as clicking it through.
     */
    public function test_an_order_is_placed_over_the_api()
    {
        $item = CatalogItem::create([
            'name' => 'Tablet | 512GB | Cellular',
            'category' => 'Tablets',
            'product_type' => 'standard',
            'vendor_sku' => '5550001',
            'mfr_part_number' => 'PART-0001/A',
            'estimated_cost' => 1729.00,
            'price_type' => 'estimate',
            'model_id' => AssetModel::factory()->create()->getKey(),
            'supplier_id' => $this->supplier()->id,
            'show_in_store' => 1,
        ]);

        $placer = $this->procurement();
        Passport::actingAs($placer);

        $response = $this->postJson(route('api.store-orders.store'), [
            'items' => [['catalog_item_id' => $item->id, 'quantity' => 1]],
            'notes' => 'Placed over the API',
        ])->assertOk()->assertJsonPath('status', 'success');

        $order = StoreOrder::with('items')->sole();
        $this->assertSame($placer->id, (int) $order->user_id);
        $this->assertSame('pending', $order->status);
        $this->assertSame('PART-0001/A', $order->items->first()->mfr_part_number);
        $this->assertSame(1729.0, (float) $order->items->first()->unit_cost);
        $this->assertSame($order->reference(), $response->json('payload.reference'));
    }

    public function test_an_order_of_only_hidden_rows_is_refused_and_not_kept()
    {
        $item = CatalogItem::create([
            'name' => 'Hidden row',
            'category' => 'Accessories',
            'product_type' => 'standard',
            'vendor_sku' => '1234567',
            'estimated_cost' => 10,
            'price_type' => 'estimate',
            'show_in_store' => 0,
        ]);

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.store'), [
            'items' => [['catalog_item_id' => $item->id, 'quantity' => 1]],
        ])->assertStatus(422);

        $this->assertSame(0, StoreOrder::count());
    }

    public function test_procurement_can_place_a_request_for_an_existing_requester()
    {
        Mail::fake();
        $requester = User::factory()->create();
        $item = CatalogItem::create([
            'name' => 'Wireless keyboard and mouse',
            'product_type' => 'standard',
            'price_type' => 'estimate',
            'category' => 'Accessories',
            'estimated_cost' => 60,
            'show_in_store' => true,
        ]);
        $actor = $this->procurement();
        Passport::actingAs($actor);

        $this->postJson(route('api.store-orders.store'), [
            'requester_id' => $requester->id,
            'items' => [['catalog_item_id' => $item->id, 'quantity' => 2]],
        ])->assertOk()->assertJsonPath('payload.requester.id', $requester->id);

        $order = StoreOrder::sole();
        $this->assertSame($requester->id, (int) $order->user_id);
        $this->assertNull($order->purchase_order_id);
        $this->assertNull($order->department_po_number);
        $this->assertNull($order->confirmed_at);
        Mail::assertSent(StoreOrderStatusMail::class,
            fn ($mail) => $mail->event === 'requested' && $mail->hasTo($requester->email));
    }

    public function test_an_ordinary_user_cannot_place_an_order_for_someone_else()
    {
        Mail::fake();
        $item = CatalogItem::create([
            'name' => 'Wireless keyboard and mouse',
            'product_type' => 'standard',
            'price_type' => 'estimate',
            'category' => 'Accessories',
            'estimated_cost' => 60,
            'show_in_store' => true,
        ]);
        Passport::actingAs(User::factory()->create());
        $this->postJson(route('api.store-orders.store'), [
            'requester_id' => User::factory()->create()->id,
            'items' => [['catalog_item_id' => $item->id, 'quantity' => 1]],
        ])->assertForbidden();
        $this->assertSame(0, StoreOrder::count());
        Mail::assertNothingSent();
    }

    public function test_an_inactive_requester_is_rejected()
    {
        Mail::fake();
        $item = CatalogItem::create([
            'name' => 'Wireless keyboard and mouse',
            'product_type' => 'standard',
            'price_type' => 'estimate',
            'category' => 'Accessories',
            'estimated_cost' => 60,
            'show_in_store' => true,
        ]);
        Passport::actingAs($this->procurement());
        $this->postJson(route('api.store-orders.store'), [
            'requester_id' => User::factory()->create(['activated' => false])->id,
            'items' => [['catalog_item_id' => $item->id, 'quantity' => 1]],
        ])->assertOk()->assertJsonPath('status', 'error')->assertJsonStructure(['messages' => ['requester_id']]);
        $this->assertSame(0, StoreOrder::count());
    }

    public function test_approval_can_copy_the_requester_on_a_quote_request()
    {
        Mail::fake();
        $requester = User::factory()->create();
        $order = $this->orderFor($requester);
        Passport::actingAs($this->procurement());
        $this->postJson(route('api.store-orders.decide', $order->id), [
            'decision' => 'approved',
            'funding_account' => 'purchase_admin',
            'cc_requester' => true,
        ])->assertOk()
            ->assertJsonPath('payload.vendor_send.sent', true)
            ->assertJsonPath('payload.vendor_send.cc', fn ($cc) => in_array($requester->email, $cc));

        Mail::assertSent(StoreVendorOrderMail::class, fn ($mail) => $mail->hasCc($requester->email));
        $this->assertNull($order->fresh()->confirmed_at);
        Mail::assertSent(StoreOrderStatusMail::class,
            fn ($mail) => $mail->event === 'ordered' && $mail->hasTo($requester->email));
    }

    public function test_explicit_requester_copy_is_kept_out_of_test_sends()
    {
        Mail::fake();
        $requester = User::factory()->create();
        $order = $this->orderFor($requester);
        $order->update(['status' => 'approved']);
        $actor = $this->procurement();
        Passport::actingAs($actor);
        $this->postJson(route('api.store-orders.send-vendor'), [
            'orders' => [$order->id],
            'test' => true,
            'cc_requester' => true,
        ])->assertOk()->assertJsonPath('payload.cc', []);
        Mail::assertSent(StoreVendorOrderMail::class,
            fn ($mail) => $mail->hasTo($actor->email) && ! $mail->hasCc($requester->email));
        $this->assertNull($order->fresh()->vendor_sent_at);
    }

    public function test_the_vendor_message_requests_a_quote_without_authorizing_a_purchase()
    {
        $mail = new StoreVendorOrderMail(collect([$this->orderFor(User::factory()->create())]));
        $this->assertStringContainsString('Quote request', $mail->envelope()->subject);
        $html = $mail->render();
        $this->assertStringContainsString('do not place an order', $html);
        $this->assertStringContainsString('Wait for explicit purchase authorization', $html);
        $this->assertStringNotContainsString('please place the following order', $html);
    }

    public function test_recording_and_confirming_a_quote_notify_the_requester_once_per_transition()
    {
        Mail::fake();
        $requester = User::factory()->create();
        $order = $this->orderFor($requester);
        $order->update(['status' => 'ordered', 'vendor_sent_at' => now()]);
        Passport::actingAs($this->procurement());
        $quote = ['quote_number' => 'Q-202', 'quote_total' => 250, 'quote_expires_at' => '2027-02-01'];

        $this->postJson(route('api.store-orders.quote', $order->id), $quote)->assertOk();
        $this->postJson(route('api.store-orders.quote', $order->id), $quote)->assertOk();
        Mail::assertSent(StoreOrderStatusMail::class, 1);
        Mail::assertSent(StoreOrderStatusMail::class,
            fn ($mail) => $mail->event === 'quoted' && $mail->hasTo($requester->email));
        $this->assertNull($order->fresh()->confirmed_at);

        $this->postJson(route('api.store-orders.quote', $order->id), ['confirm' => true])->assertOk();
        $this->postJson(route('api.store-orders.quote', $order->id), ['confirm' => true])->assertOk();
        Mail::assertSent(StoreOrderStatusMail::class, 2);
        Mail::assertSent(StoreOrderStatusMail::class,
            fn ($mail) => $mail->event === 'confirmed' && $mail->hasTo($requester->email));
    }

    public function test_a_requester_supplied_po_cannot_approve_an_order_over_the_api(): void
    {
        Mail::fake();
        $requester = User::factory()->create();
        Passport::actingAs($requester);
        $item = CatalogItem::create([
            'name' => 'Example keyboard', 'product_type' => 'standard',
            'price_type' => 'estimate', 'category' => 'Accessories',
            'estimated_cost' => 60, 'show_in_store' => true,
        ]);
        $this->postJson(route('api.store-orders.store'), [
            'department_po_number' => 'PO-EXAMPLE-APPROVAL',
            'items' => [['catalog_item_id' => $item->id, 'quantity' => 1]],
        ])->assertOk()->assertJsonPath('payload.status', 'pending');
        $order = StoreOrder::sole();
        $this->assertSame('PO-EXAMPLE-APPROVAL', $order->department_po_number);
        $this->assertNull($order->decided_at);
        $this->assertNull($order->decided_by);
        $this->assertNull($order->vendor_sent_at);
        Mail::assertNotSent(StoreVendorOrderMail::class);
    }

    public function test_a_closed_schedule_does_not_place_or_email_an_approved_order()
    {
        Mail::fake();
        ProcurementSetting::put('lease_open_schedules', '[]');
        $order = $this->orderFor(User::factory()->create());
        $order->update(['status' => 'approved', 'funding_account' => 'lease_admin', 'lease_schedule' => '100000-009']);
        $this->assertFalse($order->readyForVendor());
        $result = app(StoreVendorOrderDispatch::class)->send(collect([$order]), $this->procurement());
        $this->assertFalse($result['sent']);
        $this->assertSame('approved', $order->fresh()->status);
        $this->assertNull($order->fresh()->vendor_sent_at);
        Mail::assertNotSent(StoreVendorOrderMail::class);
    }

    public function test_a_lease_approval_sends_with_the_purchase_order_its_schedule_uses()
    {
        Mail::fake();

        $purchaseOrder = PurchaseOrder::factory()->create(['po_number' => 'P0099400']);
        $earlier = $this->orderFor(User::factory()->create());
        $earlier->update(['status' => 'ordered', 'funding_account' => 'lease_admin', 'lease_schedule' => '100000-009', 'purchase_order_id' => $purchaseOrder->id]);

        $order = $this->orderFor(User::factory()->create(), withPurchaseOrder: false);

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.decide', $order->id), [
            'decision' => 'approved',
            'funding_account' => 'lease_admin',
            'lease_schedule' => '100000-009',
        ])
            ->assertOk()
            ->assertJsonPath('payload.vendor_send.sent', true);

        $this->assertSame($purchaseOrder->id, $order->fresh()->purchase_order_id);
        Mail::assertSent(StoreVendorOrderMail::class, fn ($mail) => str_contains($mail->envelope()->subject, 'P0099400')
            && ! str_contains($mail->envelope()->subject, 'purchase order to follow'));
    }

    public function test_a_schedule_split_across_purchase_orders_leaves_the_order_unattached()
    {
        Mail::fake();

        foreach (['P0099401', 'P0099402'] as $number) {
            $earlier = $this->orderFor(User::factory()->create());
            $earlier->update(['status' => 'ordered', 'funding_account' => 'lease_admin', 'lease_schedule' => '100000-009',
                'purchase_order_id' => PurchaseOrder::factory()->create(['po_number' => $number])->id]);
        }

        $order = $this->orderFor(User::factory()->create(), withPurchaseOrder: false);

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.decide', $order->id), [
            'decision' => 'approved',
            'funding_account' => 'lease_admin',
            'lease_schedule' => '100000-009',
        ])->assertOk();

        $this->assertNull($order->fresh()->purchase_order_id);
        $this->assertNull($order->fresh()->vendor_sent_at);
        Mail::assertNotSent(StoreVendorOrderMail::class);
    }

    public function test_a_purchase_order_without_a_purchase_order_is_held_until_one_is_attached()
    {
        Mail::fake();

        $order = $this->orderFor(User::factory()->create(), withPurchaseOrder: false);
        $purchaseOrder = PurchaseOrder::factory()->create(['po_number' => 'P0099500']);

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.decide', $order->id), [
            'decision' => 'approved',
            'funding_account' => 'purchase_admin',
        ])->assertOk()->assertJsonPath('payload.status', 'approved');

        Mail::assertNotSent(StoreVendorOrderMail::class);

        $this->postJson(route('api.store-orders.attach'), [
            'orders' => [$order->id],
            'purchase_order_id' => $purchaseOrder->id,
        ])->assertOk();

        $this->assertNotNull($order->fresh()->vendor_sent_at);
        Mail::assertSent(StoreVendorOrderMail::class, fn ($mail) => str_contains($mail->envelope()->subject, 'P0099500'));
    }

    public function test_the_purchase_order_can_be_given_with_the_approval()
    {
        Mail::fake();

        $order = $this->orderFor(User::factory()->create(), withPurchaseOrder: false);
        $purchaseOrder = PurchaseOrder::factory()->create(['po_number' => 'P0099600']);

        Passport::actingAs($this->procurement());

        $this->postJson(route('api.store-orders.decide', $order->id), [
            'decision' => 'approved',
            'funding_account' => 'purchase_admin',
            'purchase_order_id' => $purchaseOrder->id,
        ])->assertOk()->assertJsonPath('payload.vendor_send.sent', true);

        $this->assertSame($purchaseOrder->id, $order->fresh()->purchase_order_id);
    }
}
