<?php

namespace Tests\Feature\Orders;

use App\Mail\StoreOrderStatusMail;
use App\Models\Asset;
use App\Models\AssetModel;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Statuslabel;
use App\Models\StoreOrder;
use App\Models\StoreOrderItem;
use App\Models\User;
use App\Services\ArrivalAllocator;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The eight-MacBooks case: CDW ships eight, five were ordered through
 * the store, three are extras. The webhook claims the five automatically;
 * the extras land as stock. Allocation is the human pairing of an extra
 * with a request that appeared after the shipment — same end state as the
 * automatic claim, chosen instead of FIFO.
 */
class ArrivalAllocationTest extends TestCase
{
    private Statuslabel $pending;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pending = Statuslabel::factory()->create([
            'name' => 'New (Arrived)', 'pending' => 1, 'archived' => 0, 'deployable' => 0,
        ]);
    }

    private function waitingAsset(AssetModel $model, int $storeOrderId, string $name = 'Frida Kahlo'): Asset
    {
        return Asset::factory()->create([
            'model_id' => $model->id,
            'status_id' => $this->pending->id,
            'serial' => null,
            'name' => $name,
            'order_number' => 'ECU-STORE-'.$storeOrderId,
            'assigned_to' => null,
        ]);
    }

    private function arrivalAsset(AssetModel $model, string $serial = 'C02ARRIVED1'): Asset
    {
        return Asset::factory()->create([
            'model_id' => $model->id,
            'status_id' => $this->pending->id,
            'serial' => $serial,
            'order_number' => 'CDW123456',
            'purchase_cost' => 2811.50,
            'purchase_date' => '2026-07-28',
            'assigned_to' => null,
        ]);
    }

    public function test_the_pools_are_disjoint_and_correctly_scoped()
    {
        $model = AssetModel::factory()->create();
        $storeOrder = StoreOrder::create(['user_id' => User::factory()->create()->id, 'status' => 'ordered']);

        $waiting = $this->waitingAsset($model, $storeOrder->id);
        $arrival = $this->arrivalAsset($model);

        // Deployed hardware and claimed records belong to neither pool.
        Asset::factory()->create(['serial' => 'C02DEPLOYED', 'assigned_to' => User::factory()->create()->id,
            'assigned_type' => User::class, 'status_id' => $this->pending->id]);

        $allocator = app(ArrivalAllocator::class);

        $this->assertSame([$arrival->id], $allocator->unallocatedArrivals()->pluck('id')->all());
        $this->assertSame([$waiting->id], $allocator->waitingRequests()->pluck('id')->all());
    }

    public function test_allocation_moves_the_physical_facts_and_keeps_the_identity()
    {
        Mail::fake();

        $model = AssetModel::factory()->create();
        $requester = User::factory()->create();
        $storeOrder = StoreOrder::create(['user_id' => $requester->id, 'status' => 'ordered']);
        StoreOrderItem::create(['store_order_id' => $storeOrder->id, 'description' => 'MacBook Air',
            'quantity' => 1, 'unit_cost' => 2100]);

        $waiting = $this->waitingAsset($model, $storeOrder->id);
        $arrival = $this->arrivalAsset($model);

        // The CDW order's line item points at the arrival record.
        $cdwOrder = Order::create(['order_number' => 'CDW123456', 'status' => 'shipped']);
        $line = OrderItem::create(['order_id' => $cdwOrder->id, 'item_type' => Asset::class,
            'item_id' => $arrival->id, 'quantity' => 1, 'unit_cost' => 2811.50]);

        app(ArrivalAllocator::class)->allocate($arrival, $waiting);

        $waiting->refresh();

        // Physical facts travelled; identity stayed.
        $this->assertSame('C02ARRIVED1', $waiting->serial);
        $this->assertEqualsWithDelta(2811.50, (float) $waiting->purchase_cost, 0.01);
        $this->assertSame('Frida Kahlo', $waiting->name);
        $this->assertSame('ECU-STORE-'.$storeOrder->id, $waiting->order_number);

        // The CDW line now names the surviving record; the arrival is gone.
        $this->assertSame($waiting->id, (int) $line->fresh()->item_id);
        $this->assertNull(Asset::find($arrival->id));

        // And the requester's order shipped, with the email to prove it.
        $storeOrder->refresh();
        $this->assertNotNull($storeOrder->shipped_at);
        Mail::assertSent(StoreOrderStatusMail::class, fn ($mail) => $mail->event === 'shipped'
            && $mail->hasTo($requester->email));
    }

    public function test_a_different_model_never_allocates()
    {
        $storeOrder = StoreOrder::create(['user_id' => User::factory()->create()->id, 'status' => 'ordered']);
        $waiting = $this->waitingAsset(AssetModel::factory()->create(), $storeOrder->id);
        $arrival = $this->arrivalAsset(AssetModel::factory()->create());

        $this->expectException(\InvalidArgumentException::class);
        app(ArrivalAllocator::class)->allocate($arrival, $waiting);
    }

    public function test_the_unmatched_page_offers_the_pairing()
    {
        $model = AssetModel::factory()->create(['name' => 'MacBook Air 13-inch (M5)']);
        $storeOrder = StoreOrder::create(['user_id' => User::factory()->create()->id, 'status' => 'ordered']);
        $waiting = $this->waitingAsset($model, $storeOrder->id, 'Lorand Example');
        $arrival = $this->arrivalAsset($model, 'C02EXTRA1');

        // The board's Allocate column lists the arrival and opens the
        // workbench; the list view carries only a doorway with the count.
        $this->actingAs(User::factory()->superuser()->create())
            ->get(route('orders.index'))
            ->assertOk()
            ->assertSee(route('orders.unmatched', [], false), false)
            ->assertSee('C02EXTRA1', false);

        $this->actingAs(User::factory()->superuser()->create())
            ->get(route('orders.index', ['view' => 'list']))
            ->assertOk()
            ->assertSee(route('orders.unmatched', [], false), false)
            ->assertDontSee('C02EXTRA1', false);

        $page = $this->actingAs(User::factory()->superuser()->create())
            ->get(route('orders.unmatched'))
            ->assertOk();

        $page->assertSee('Awaiting allocation', false);
        $page->assertSee('C02EXTRA1', false);
        $page->assertSee('Lorand Example', false);
        $page->assertSee($waiting->asset_tag, false);
    }

    public function test_an_arrival_with_no_matching_model_reads_as_stock()
    {
        $this->arrivalAsset(AssetModel::factory()->create(), 'C02LONELY1');

        $this->actingAs(User::factory()->superuser()->create())
            ->get(route('orders.unmatched'))
            ->assertOk()
            ->assertSee('C02LONELY1', false)
            ->assertSee('it stays as stock', false);
    }

    private function pendingLabel(string $name): Statuslabel
    {
        return Statuslabel::factory()->create([
            'name' => $name, 'pending' => 1, 'archived' => 0, 'deployable' => 0,
        ]);
    }

    public function test_only_intake_statuses_count_as_arrivals()
    {
        $model = AssetModel::factory()->create();
        $expected = [$this->arrivalAsset($model, 'arrival-serial-one')->id];

        foreach (['New (Inventoried)', 'New (Provisioned)'] as $name) {
            $asset = $this->arrivalAsset($model, 'arrival-'.md5($name));
            $asset->update(['status_id' => $this->pendingLabel($name)->id]);
            $expected[] = $asset->id;
        }

        foreach (['Damaged', 'Missing', 'Processing Return', 'Processing Donation', 'Processing Recycling', 'New (Ordered)'] as $name) {
            $this->arrivalAsset($model, 'arrival-'.md5($name))->update(['status_id' => $this->pendingLabel($name)->id]);
        }

        $this->assertEqualsCanonicalizing(
            $expected,
            app(ArrivalAllocator::class)->unallocatedArrivals()->pluck('id')->all(),
        );
    }

    public function test_a_received_line_counts_for_an_ordered_device_but_not_a_damaged_one()
    {
        $model = AssetModel::factory()->create();
        $ordered = $this->arrivalAsset($model, 'arrival-serial-received');
        $ordered->update(['status_id' => $this->pendingLabel('New (Ordered)')->id]);
        $damaged = $this->arrivalAsset($model, 'arrival-serial-damaged');
        $damaged->update(['status_id' => $this->pendingLabel('Damaged')->id]);

        $order = Order::create(['order_number' => 'CDW777', 'status' => 'shipped']);
        foreach ([$ordered, $damaged] as $asset) {
            OrderItem::create(['order_id' => $order->id, 'item_type' => Asset::class, 'item_id' => $asset->id,
                'quantity' => 1, 'unit_cost' => 1, 'received_at' => now()]);
        }

        $this->assertSame([$ordered->id], app(ArrivalAllocator::class)->unallocatedArrivals()->pluck('id')->all());
    }

    public function test_a_device_outside_the_queue_cannot_be_allocated_by_hand()
    {
        $model = AssetModel::factory()->create();
        $storeOrder = StoreOrder::create(['user_id' => User::factory()->create()->id, 'status' => 'ordered']);
        $waiting = $this->waitingAsset($model, $storeOrder->id);
        $damaged = $this->arrivalAsset($model, 'arrival-serial-damaged');
        $damaged->update(['status_id' => $this->pendingLabel('Damaged')->id]);

        $this->actingAs(User::factory()->superuser()->create())
            ->post(route('orders.allocate'), ['arrival_id' => $damaged->id, 'waiting_id' => $waiting->id])
            ->assertSessionHas('error', trans('admin/orders/general.allocate_not_arrival'));

        $this->assertNull($waiting->fresh()->serial);
        $this->assertNotNull(Asset::find($damaged->id));
    }

    public function test_the_api_lists_pairs_and_allocates_arrivals()
    {
        Mail::fake();
        $model = AssetModel::factory()->create();
        $storeOrder = StoreOrder::create(['user_id' => User::factory()->create()->id, 'status' => 'ordered']);
        $waiting = $this->waitingAsset($model, $storeOrder->id);
        $arrival = $this->arrivalAsset($model, 'arrival-serial-api');
        $damaged = $this->arrivalAsset($model, 'arrival-serial-damaged');
        $damaged->update(['status_id' => $this->pendingLabel('Damaged')->id]);

        $this->actingAsForApi(User::factory()->superuser()->create());
        $this->getJson(route('api.orders.unmatched'))
            ->assertOk()
            ->assertJsonPath('payload.total', 1)
            ->assertJsonPath('payload.arrivals.0.id', $arrival->id)
            ->assertJsonPath('payload.arrivals.0.candidate_ids', [$waiting->id]);
        $this->getJson(route('api.orders.board'))->assertOk()->assertJsonPath('payload.allocate_count', 1);

        $this->postJson(route('api.orders.allocate'), ['arrival_id' => $damaged->id, 'waiting_id' => $waiting->id])
            ->assertJsonPath('status', 'error');
        $this->postJson(route('api.orders.allocate'), ['arrival_id' => $arrival->id, 'waiting_id' => $waiting->id])
            ->assertJsonPath('status', 'success')->assertJsonPath('payload.id', $waiting->id);
        $this->assertSame('arrival-serial-api', $waiting->fresh()->serial);
        $this->getJson(route('api.orders.unmatched'))->assertJsonPath('payload.total', 0);
    }

    public function test_the_order_api_pages_need_permission()
    {
        $this->actingAsForApi(User::factory()->create());
        $this->getJson(route('api.orders.board'))->assertForbidden();
        $this->getJson(route('api.orders.unmatched'))->assertForbidden();
        $this->postJson(route('api.orders.allocate'), [])->assertForbidden();
    }
}
