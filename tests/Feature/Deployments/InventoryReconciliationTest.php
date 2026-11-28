<?php

namespace Tests\Feature\Deployments;

use App\Models\Actionlog;
use App\Models\Asset;
use App\Models\DeploymentItem;
use App\Models\DeploymentStage;
use App\Models\DeploymentWave;
use App\Models\InventoryCheck;
use App\Models\Location;
use App\Models\Statuslabel;
use App\Models\User;
use Tests\TestCase;

/**
 * Physical reconciliation: a storage check is done only when its location
 * and its status are both confirmed, every move is in the device's history,
 * and a display check is settled by the serial landing on an asset.
 */
class InventoryReconciliationTest extends TestCase
{
    private Statuslabel $active;

    private Location $room;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->active = Statuslabel::factory()->rtd()->create(['name' => 'Active']);
        $this->room = Location::factory()->create(['name' => 'Room A']);
        $this->admin = User::factory()->superuser()->create();
    }

    private function shelfAsset(string $tag): Asset
    {
        $asset = Asset::factory()->create(['asset_tag' => $tag, 'status_id' => $this->active->id]);
        Asset::whereKey($asset->id)->update([
            'assigned_to' => null,
            'assigned_type' => null,
            'rtd_location_id' => $this->room->id,
            'location_id' => $this->room->id,
        ]);

        return $asset->fresh();
    }

    private function stagedItem(Asset $asset): DeploymentItem
    {
        $stage = DeploymentStage::firstOrCreate(['slug' => 'arrived'], ['name' => 'Arrived']);
        $stage->is_on_hand = true;
        $stage->save();

        return DeploymentItem::create([
            'wave_id' => DeploymentWave::create(['name' => 'Intake', 'fiscal_year' => 'FY2026-27'])->id,
            'asset_id' => $asset->id,
            'stage_id' => $stage->id,
        ]);
    }

    private function startRound(string $round = 'December 2026'): void
    {
        $this->actingAs($this->admin, 'web')
            ->post(route('deployments.checks.start'), ['round' => $round])
            ->assertSessionHas('success');
    }

    private function confirm(InventoryCheck $check, string $field, int $value, ?int $expected)
    {
        return $this->actingAs($this->admin, 'web')->postJson(route('deployments.checks.confirm', $check), [
            'field' => $field, 'value' => $value, 'expected' => $expected,
        ]);
    }

    private function notes(Asset $asset): array
    {
        return Actionlog::where('item_type', Asset::class)->where('item_id', $asset->id)
            ->whereNotNull('note')->pluck('note')->all();
    }

    public function test_a_round_lists_everything_in_storage_once()
    {
        $shelf = $this->shelfAsset('SHELF-1');
        $staged = $this->shelfAsset('STAGED-1');
        $this->stagedItem($staged);
        $out = $this->shelfAsset('OUT-1');
        Asset::whereKey($out->id)->update(['assigned_to' => $this->admin->id, 'assigned_type' => User::class]);

        $this->startRound();
        $this->startRound();

        $this->assertEqualsCanonicalizing([$shelf->id, $staged->id], InventoryCheck::pluck('asset_id')->all());
    }

    public function test_done_needs_both_location_and_status()
    {
        $asset = $this->shelfAsset('SHELF-1');
        $this->startRound();
        $check = InventoryCheck::firstOrFail();

        $this->confirm($check, 'location', $this->room->id, $this->room->id)->assertOk()->assertJson(['done' => false]);
        $this->assertNull($check->fresh()->completed_at);

        $this->confirm($check, 'status', $this->active->id, $this->active->id)->assertOk()->assertJson(['done' => true]);
        $this->assertNotNull($check->fresh()->completed_at);
        $this->assertContains('Inventory reconciliation (December 2026): location confirmed as Room A.', $this->notes($asset));
        $this->assertContains('Inventory reconciliation (December 2026): status confirmed as Active.', $this->notes($asset));

        $this->get(route('deployments.storage'))->assertOk()->assertDontSee('data-check-id="'.$check->id.'"', false);
        $this->get(route('deployments.storage', ['check_state' => 'done']))->assertOk()->assertSee('data-check-id="'.$check->id.'"', false);
    }

    public function test_changing_a_value_corrects_the_asset()
    {
        $asset = $this->shelfAsset('SHELF-1');
        $found = Location::factory()->create(['name' => 'Room B']);
        $damaged = Statuslabel::factory()->create(['name' => 'Damaged', 'pending' => 1, 'deployable' => 0, 'archived' => 0]);
        $this->startRound();
        $check = InventoryCheck::firstOrFail();

        $this->confirm($check, 'location', $found->id, $this->room->id)->assertOk();
        $this->confirm($check, 'status', $damaged->id, $this->active->id)->assertOk()->assertJson(['done' => true]);

        $asset->refresh();
        $this->assertEquals($found->id, $asset->rtd_location_id);
        $this->assertEquals($found->id, $asset->location_id);
        $this->assertEquals($damaged->id, $asset->status_id);
    }

    public function test_a_stale_page_writes_nothing()
    {
        $asset = $this->shelfAsset('SHELF-1');
        $moved = Location::factory()->create();
        $this->startRound();
        $check = InventoryCheck::firstOrFail();
        Asset::whereKey($asset->id)->update(['rtd_location_id' => $moved->id]);

        $this->confirm($check, 'location', $this->room->id, $this->room->id)->assertStatus(422);

        $this->assertEquals($moved->id, $asset->fresh()->rtd_location_id);
        $this->assertNull($check->fresh()->location_confirmed_at);
    }

    public function test_a_move_after_confirming_needs_the_location_confirmed_again()
    {
        $asset = $this->shelfAsset('SHELF-1');
        $moved = Location::factory()->create();
        $this->startRound();
        $check = InventoryCheck::firstOrFail();
        $this->confirm($check, 'location', $this->room->id, $this->room->id)->assertOk();

        $this->post(route('deployments.storage.move'), ['asset_id' => $asset->id, 'location_id' => $moved->id]);
        $this->confirm($check, 'status', $this->active->id, $this->active->id)->assertOk()->assertJson(['done' => false]);

        $check->refresh();
        $this->assertNull($check->location_confirmed_at);
        $this->confirm($check, 'location', $moved->id, $moved->id)->assertOk()->assertJson(['done' => true]);
    }

    public function test_a_staged_device_with_no_room_is_given_one()
    {
        $asset = $this->shelfAsset('STAGED-1');
        $item = $this->stagedItem($asset);
        $this->startRound();
        $check = InventoryCheck::firstOrFail();

        $this->confirm($check, 'location', $this->room->id, null)->assertOk();

        $this->assertEquals($this->room->id, $item->fresh()->storage_location_id);
        $this->assertContains('Storage room changed from no room to Room A.', $this->notes($asset));
    }

    public function test_every_storage_move_is_in_the_asset_history()
    {
        $to = Location::factory()->create(['name' => 'Room B']);
        $shelf = $this->shelfAsset('SHELF-1');
        $staged = $this->shelfAsset('STAGED-1');
        $item = $this->stagedItem($staged);

        $this->actingAs($this->admin, 'web')
            ->post(route('deployments.storage.move'), ['asset_id' => $shelf->id, 'location_id' => $to->id]);
        $this->post(route('deployments.storage.stage-move'), ['item_ids' => [$item->id], 'location_id' => $to->id]);

        $log = Actionlog::where('item_type', Asset::class)->where('item_id', $shelf->id)
            ->where('note', 'Moved to another storage room.')->firstOrFail();
        $this->assertEquals($this->admin->id, $log->created_by);
        $meta = json_decode($log->log_meta, true);
        $this->assertEquals($this->room->id, $meta['rtd_location_id']['old']);
        $this->assertEquals($to->id, $meta['rtd_location_id']['new']);
        $this->assertContains('Storage room changed from no room to Room B.', $this->notes($staged));
    }

    public function test_check_again_returns_a_finished_check_to_pending()
    {
        $this->shelfAsset('SHELF-1');
        $this->startRound();
        $check = InventoryCheck::firstOrFail();
        $this->confirm($check, 'location', $this->room->id, $this->room->id);
        $this->confirm($check, 'status', $this->active->id, $this->active->id);

        $this->postJson(route('deployments.checks.reopen', $check))->assertOk()->assertJson(['done' => false]);

        $this->assertNull($check->fresh()->status_confirmed_at);
    }

    private function reportDisplay(string $serial, array $held = [])
    {
        return $this->actingAsForApi($this->admin)->postJson(route('api.deployments.checks.displays'), [
            'displays' => [[
                'serial' => $serial, 'name' => 'Monitor', 'host_name' => 'Desk computer',
                'reason' => 'Someone holds a monitor', 'held_asset_ids' => $held,
            ]],
        ]);
    }

    public function test_the_same_monitor_takes_the_reported_serial()
    {
        $held = Asset::factory()->create(['serial' => 'label-serial']);
        $this->reportDisplay('reported-serial', [$held->id])->assertOk()->assertJsonPath('payload.pending', 1);
        $check = InventoryCheck::where('kind', 'display')->firstOrFail();

        $this->actingAs($this->admin, 'web')->get(route('deployments.storage'))->assertOk()->assertSee('REPORTED-SERIAL');
        $this->postJson(route('deployments.checks.same', $check), ['asset_id' => $held->id])
            ->assertOk()->assertJson(['done' => true]);

        $this->assertSame('REPORTED-SERIAL', $held->fresh()->serial);
        $this->assertEquals($held->id, $check->fresh()->asset_id);
    }

    public function test_only_a_listed_monitor_can_take_the_serial()
    {
        $other = Asset::factory()->create(['serial' => 'unrelated']);
        $this->reportDisplay('reported-serial');

        $this->actingAs($this->admin, 'web')
            ->postJson(route('deployments.checks.same', InventoryCheck::firstOrFail()), ['asset_id' => $other->id])
            ->assertStatus(422);

        $this->assertSame('unrelated', $other->fresh()->serial);
    }

    public function test_a_new_asset_with_the_serial_settles_the_check_and_silence_does_not()
    {
        $this->reportDisplay('reported-serial');
        $check = InventoryCheck::firstOrFail();

        $this->actingAsForApi($this->admin)
            ->postJson(route('api.deployments.checks.displays'), ['displays' => []])->assertOk();
        $this->assertNull($check->fresh()->completed_at);

        Asset::factory()->create(['serial' => 'reported-serial']);
        $this->assertNotNull($check->fresh()->completed_at);
    }

    public function test_a_display_closed_with_a_note_reopens_when_reported_again()
    {
        $this->reportDisplay('reported-serial');
        $check = InventoryCheck::firstOrFail();

        $this->actingAs($this->admin, 'web');
        $this->postJson(route('deployments.checks.close', $check), [])->assertJson(['status' => 'error']);
        $this->assertNull($check->fresh()->completed_at);
        $this->postJson(route('deployments.checks.close', $check), ['notes' => 'Personal monitor'])
            ->assertOk()->assertJson(['done' => true]);

        $this->reportDisplay('reported-serial');
        $this->assertNull($check->fresh()->completed_at);
        $this->assertSame(1, InventoryCheck::count());
    }

    public function test_the_api_lists_and_confirms_checks()
    {
        $this->shelfAsset('SHELF-1');
        $this->actingAsForApi($this->admin)
            ->postJson(route('api.deployments.checks.start'), ['round' => 'December 2026'])
            ->assertOk()->assertJsonPath('payload.added', 1);

        $this->postJson(route('api.deployments.checks.confirm', InventoryCheck::firstOrFail()), [
            'field' => 'location', 'value' => $this->room->id, 'expected' => $this->room->id,
        ])->assertOk()->assertJsonPath('payload.location.confirmed', true);

        $this->getJson(route('api.deployments.checks.index', ['state' => 'pending']))
            ->assertOk()
            ->assertJsonPath('payload.round', 'December 2026')
            ->assertJsonPath('payload.rows.0.asset.asset_tag', 'SHELF-1')
            ->assertJsonPath('payload.rows.0.status.confirmed', false);
    }

    public function test_readers_can_see_checks_but_not_change_them()
    {
        $this->shelfAsset('SHELF-1');
        $this->startRound();
        $check = InventoryCheck::firstOrFail();
        $viewer = User::factory()->create([
            'permissions' => json_encode(['procurement.view' => '1', 'deployments.view' => '1']),
        ]);

        $this->actingAs($viewer, 'web')->get(route('deployments.storage'))
            ->assertOk()
            ->assertSee('data-check-id="'.$check->id.'"', false)
            ->assertDontSee(route('deployments.checks.confirm', $check), false);
        $this->postJson(route('deployments.checks.confirm', $check), [
            'field' => 'location', 'value' => $this->room->id, 'expected' => $this->room->id,
        ])->assertForbidden();
        $this->actingAsForApi($viewer)
            ->postJson(route('api.deployments.checks.displays'), ['displays' => []])->assertForbidden();
    }
}
