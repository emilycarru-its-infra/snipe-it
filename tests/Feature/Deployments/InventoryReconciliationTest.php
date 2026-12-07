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
            'wave_id' => DeploymentWave::firstOrCreate(['name' => 'Intake'], ['fiscal_year' => 'FY2026-27'])->id,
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

    public function test_the_reconciliation_page_shows_only_the_table_and_keeps_its_filters()
    {
        $this->shelfAsset('SHELF-1');
        $this->startRound();

        $this->actingAs($this->admin, 'web')->get(route('deployments.storage.reconciliation'))
            ->assertOk()
            ->assertSee('data-check-id', false)
            ->assertSee('deployments/storage/reconciliation?check_state=done', false)
            ->assertDontSee('id="shelf"', false);
        $this->actingAs(User::factory()->create(), 'web')
            ->get(route('deployments.storage.reconciliation'))->assertForbidden();
    }

    public function test_a_display_row_offers_each_monitor_already_in_inventory()
    {
        $held = Asset::factory()->create(['asset_tag' => 'HELD-1', 'serial' => 'label-one']);
        $other = Asset::factory()->create(['asset_tag' => 'HELD-2', 'serial' => 'label-two']);
        $this->reportDisplay('reported-serial', [$held->id, $other->id]);

        $this->actingAs($this->admin, 'web')->get(route('deployments.storage.reconciliation'))
            ->assertOk()
            ->assertSee('HELD-1 (label-one)')
            ->assertSee('HELD-2 (label-two)')
            ->assertSee('Desk computer');
    }

    public function test_every_check_action_works_over_the_api()
    {
        $this->shelfAsset('SHELF-1');
        $this->startRound();
        $check = InventoryCheck::firstOrFail();
        $this->actingAsForApi($this->admin);
        foreach (['location' => $this->room->id, 'status' => $this->active->id] as $field => $id) {
            $this->postJson(route('api.deployments.checks.confirm', $check), ['field' => $field, 'value' => $id, 'expected' => $id]);
        }
        $this->assertNotNull($check->fresh()->completed_at);
        $this->postJson(route('api.deployments.checks.reopen', $check))
            ->assertOk()->assertJsonPath('payload.state', 'pending');

        $held = Asset::factory()->create(['serial' => 'label-serial']);
        $this->reportDisplay('reported-serial', [$held->id]);
        $display = InventoryCheck::where('serial', 'REPORTED-SERIAL')->firstOrFail();
        $this->postJson(route('api.deployments.checks.same', $display), ['asset_id' => $held->id])
            ->assertOk()->assertJsonPath('payload.state', 'done');

        $this->reportDisplay('another-serial');
        $display = InventoryCheck::where('serial', 'ANOTHER-SERIAL')->firstOrFail();
        $this->postJson(route('api.deployments.checks.close', $display), ['notes' => 'Personal monitor'])
            ->assertOk()->assertJsonPath('payload.notes', 'Personal monitor');
    }

    public function test_storage_reads_and_moves_over_the_api()
    {
        $to = Location::factory()->create(['name' => 'Room B']);
        $shelf = $this->shelfAsset('SHELF-1');
        $lost = $this->shelfAsset('NO-ROOM');
        Asset::whereKey($lost->id)->update(['rtd_location_id' => null]);
        $item = $this->stagedItem($this->shelfAsset('STAGED-1'));

        $this->actingAsForApi($this->admin)->getJson(route('api.deployments.storage.index'))
            ->assertOk()
            ->assertJsonPath('payload.shelf_total', 2)
            ->assertJsonPath('payload.unassigned.shelf.0.asset_tag', 'NO-ROOM')
            ->assertJsonPath('payload.unassigned.staged.0.item_id', $item->id);

        $this->postJson(route('api.deployments.storage.move'), ['asset_id' => $shelf->id, 'location_id' => $to->id])
            ->assertJsonPath('status', 'success')->assertJsonPath('payload.location_id', $to->id);
        $this->postJson(route('api.deployments.storage.stage-move'), ['item_ids' => [$item->id], 'location_id' => $to->id])
            ->assertJsonPath('payload.moved', 1);
        $this->assertContains('Moved to another storage room.', $this->notes($shelf));
        $this->assertEquals($to->id, $item->fresh()->storage_location_id);

        Asset::whereKey($shelf->id)->update(['assigned_to' => $this->admin->id, 'assigned_type' => User::class]);
        $this->postJson(route('api.deployments.storage.move'), ['asset_id' => $shelf->id, 'location_id' => $this->room->id])
            ->assertJsonPath('status', 'error');
        $this->assertEquals($to->id, $shelf->fresh()->rtd_location_id);
    }

    public function test_storage_rooms_are_configured_over_the_api()
    {
        $wave = DeploymentWave::create(['name' => 'Intake', 'fiscal_year' => 'FY2026-27']);
        $this->actingAsForApi($this->admin);

        $this->putJson(route('api.deployments.storage.room', $this->room), ['show' => true])
            ->assertJsonPath('payload.show_in_storage', true);
        $this->putJson(route('api.deployments.storage.config'), [
            'rooms' => [['location_id' => $this->room->id, 'capacity' => 20]],
            'waves' => [$wave->id => $this->room->id],
        ])->assertJsonPath('status', 'success');
        $this->assertEquals(20, $this->room->fresh()->storage_capacity);
        $this->assertEquals($this->room->id, $wave->fresh()->storage_location_id);

        // Leaving the list out changes nothing.
        $this->putJson(route('api.deployments.storage.config'), [])->assertJsonPath('status', 'error');
        $this->assertEquals(20, $this->room->fresh()->storage_capacity);

        $reader = User::factory()->create([
            'permissions' => json_encode(['procurement.view' => '1', 'deployments.view' => '1']),
        ]);
        $this->actingAsForApi($reader)->getJson(route('api.deployments.storage.index'))->assertOk();
        $this->putJson(route('api.deployments.storage.config'), ['rooms' => []])->assertForbidden();

        // Like the page, deployments access alone is not enough.
        $deploymentsOnly = User::factory()->create([
            'permissions' => json_encode(['deployments.view' => '1', 'deployments.edit' => '1']),
        ]);
        $this->actingAsForApi($deploymentsOnly)->getJson(route('api.deployments.storage.index'))->assertForbidden();
        $this->putJson(route('api.deployments.storage.config'), ['rooms' => []])->assertForbidden();
        $this->assertEquals(20, $this->room->fresh()->storage_capacity);
    }

    private function pendingStatus(string $name): Statuslabel
    {
        return Statuslabel::factory()->create(['name' => $name, 'pending' => 1, 'deployable' => 0, 'archived' => 0]);
    }

    public function test_missing_finishes_the_check_and_clears_the_location()
    {
        $asset = $this->shelfAsset('SHELF-1');
        $missing = $this->pendingStatus('Missing');
        $this->startRound();
        $check = InventoryCheck::firstOrFail();
        $this->confirm($check, 'location', $this->room->id, $this->room->id)->assertOk();

        $this->confirm($check, 'status', $missing->id, $this->active->id)->assertOk()->assertJson(['done' => true]);

        $asset->refresh();
        $this->assertNull($asset->rtd_location_id);
        $this->assertNull($asset->location_id);
        $this->assertEquals($missing->id, $asset->status_id);
        $this->assertNull($check->fresh()->location_confirmed_at);
        $meta = Actionlog::where('item_type', Asset::class)->where('item_id', $asset->id)
            ->where('log_meta', 'like', '%rtd_location_id%')->latest('id')->value('log_meta');
        $this->assertEquals($this->room->id, json_decode($meta, true)['rtd_location_id']['old']);

        // Found again later: the finished check still has no location.
        Asset::whereKey($asset->id)->update(['rtd_location_id' => $this->room->id]);
        $this->actingAsForApi($this->admin)->getJson(route('api.deployments.checks.index', ['state' => 'done']))
            ->assertJsonPath('payload.rows.0.location.id', null)
            ->assertJsonPath('payload.rows.0.status.name', 'Missing');
    }

    public function test_a_missing_staged_device_leaves_storage()
    {
        $missing = $this->pendingStatus('Missing');
        $asset = $this->shelfAsset('STAGED-1');
        $item = $this->stagedItem($asset);
        $item->wave->update(['storage_location_id' => $this->room->id]);
        $item->update(['storage_location_id' => $this->room->id]);
        $this->startRound();

        $this->confirm(InventoryCheck::firstOrFail(), 'status', $missing->id, $this->active->id)
            ->assertOk()->assertJson(['done' => true]);

        $this->assertNull($item->fresh()->storage_location_id);
        $this->actingAsForApi($this->admin)->getJson(route('api.deployments.storage.index'))
            ->assertJsonPath('payload.staged_total', 0)
            ->assertJsonPath('payload.shelf_total', 0);
    }

    public function test_a_checked_out_device_cannot_be_marked_missing()
    {
        $asset = $this->shelfAsset('SHELF-1');
        $missing = $this->pendingStatus('Missing');
        $this->startRound();
        Asset::whereKey($asset->id)->update(['assigned_to' => $this->admin->id, 'assigned_type' => User::class]);

        $this->confirm(InventoryCheck::firstOrFail(), 'status', $missing->id, $this->active->id)->assertStatus(422);

        $this->assertEquals($this->active->id, $asset->fresh()->status_id);
        $this->assertEquals($this->room->id, $asset->fresh()->rtd_location_id);
    }

    public function test_the_round_is_live_as_devices_leave_and_join_storage()
    {
        $leaves = $this->shelfAsset('LEAVES-1');
        $stays = $this->shelfAsset('STAYS-1');
        $this->startRound();
        $left = InventoryCheck::where('asset_id', $leaves->id)->firstOrFail();

        Asset::whereKey($leaves->id)->update(['assigned_to' => $this->admin->id, 'assigned_type' => User::class, 'location_id' => null]);
        $joins = $this->shelfAsset('JOINS-1');

        $this->actingAsForApi($this->admin)->getJson(route('api.deployments.checks.index', ['state' => 'all']))
            ->assertJsonPath('payload.pending', 2)
            ->assertJsonPath('payload.total', 2);
        $this->assertEqualsCanonicalizing([$leaves->id, $stays->id, $joins->id], InventoryCheck::pluck('asset_id')->all());
        $this->confirm($left, 'location', $this->room->id, $this->room->id)->assertStatus(422);

        // Back on the shelf, the open check is on the list again.
        Asset::whereKey($leaves->id)->update(['assigned_to' => null, 'assigned_type' => null]);
        $this->actingAsForApi($this->admin)->getJson(route('api.deployments.checks.index'))
            ->assertJsonPath('payload.pending', 3);
    }

    public function test_a_shelf_device_with_no_storage_room_shows_where_it_was_put()
    {
        $elsewhere = Location::factory()->create(['name' => 'Room C']);
        $asset = $this->shelfAsset('SHELF-1');
        Asset::whereKey($asset->id)->update(['rtd_location_id' => null, 'location_id' => $elsewhere->id]);
        $this->startRound();

        $this->actingAsForApi($this->admin)->getJson(route('api.deployments.checks.index'))
            ->assertJsonPath('payload.rows.0.location.id', $elsewhere->id);
        $this->confirm(InventoryCheck::firstOrFail(), 'location', $elsewhere->id, $elsewhere->id)->assertOk();
    }

    public function test_every_unallocated_arrival_is_in_storage_once()
    {
        $arrived = $this->pendingStatus('New (Arrived)');
        $loose = $this->shelfAsset('ARRIVAL-LOOSE');
        $staged = $this->shelfAsset('ARRIVAL-STAGED');
        $notStaged = $this->shelfAsset('ARRIVAL-WAVE');
        $damaged = $this->shelfAsset('DAMAGED-1');
        Asset::whereIn('id', [$loose->id, $staged->id, $notStaged->id])
            ->update(['status_id' => $arrived->id, 'order_number' => null]);
        Asset::whereKey($damaged->id)->update(['status_id' => $this->pendingStatus('Damaged')->id]);
        $this->stagedItem($staged);
        $planned = DeploymentStage::firstOrCreate(['slug' => 'planned'], ['name' => 'Planned']);
        $planned->is_on_hand = false;
        $planned->save();
        $this->stagedItem($notStaged)->update(['stage_id' => $planned->id]);

        $this->startRound();
        $this->assertEqualsCanonicalizing(
            [$loose->id, $staged->id, $notStaged->id],
            InventoryCheck::pluck('asset_id')->all(),
        );
        $this->actingAsForApi($this->admin)->getJson(route('api.deployments.storage.index'))
            ->assertJsonPath('payload.staged_total', 1)
            ->assertJsonPath('payload.shelf_total', 2);
    }

    public function test_locations_show_their_room_code_and_keep_the_full_name()
    {
        foreach (['X1120 - Storage' => 'X1120', 'X3105b' => 'X3105', 'Annex' => 'Annex'] as $name => $label) {
            $this->room->update(['name' => $name]);
            $asset = $this->shelfAsset('SHELF-'.$label);
            $this->startRound('Round '.$label);

            $this->actingAs($this->admin, 'web')
                ->get(route('deployments.storage.reconciliation', ['check_round' => 'Round '.$label]))
                ->assertOk()
                ->assertSee('title="'.$name.'">'.$label.'</span>', false);

            $asset->delete();
            InventoryCheck::query()->delete();
        }
    }

    public function test_every_confirmation_records_who_made_it()
    {
        $asset = $this->shelfAsset('SHELF-1');
        $this->startRound();
        $check = InventoryCheck::firstOrFail();
        $this->confirm($check, 'location', $this->room->id, $this->room->id)->assertOk();
        $other = User::factory()->superuser()->create();
        $this->actingAs($other, 'web')->postJson(route('deployments.checks.confirm', $check), [
            'field' => 'status', 'value' => $this->active->id, 'expected' => $this->active->id,
        ])->assertOk();

        $check->refresh();
        $this->assertEquals($this->admin->id, $check->location_confirmed_by);
        $this->assertEquals($other->id, $check->status_confirmed_by);
        $this->assertEquals($other->id, $check->completed_by);
        $logged = Actionlog::where('item_type', Asset::class)->where('item_id', $asset->id)
            ->where('note', 'like', 'Inventory reconciliation%')->orderBy('id')->pluck('created_by')->all();
        $this->assertEquals([$this->admin->id, $other->id], $logged);
    }

    private function undo(InventoryCheck $check, string $field)
    {
        return $this->actingAs($this->admin, 'web')->postJson(route('deployments.checks.undo', $check), ['field' => $field]);
    }

    public function test_undo_takes_back_one_confirmation_and_the_change_it_made()
    {
        $asset = $this->shelfAsset('SHELF-1');
        $other = Location::factory()->create(['name' => 'Room B']);
        $this->startRound();
        $check = InventoryCheck::firstOrFail();
        $this->confirm($check, 'location', $other->id, $this->room->id)->assertOk();
        $this->confirm($check, 'status', $this->active->id, $this->active->id)->assertOk()->assertJson(['done' => true]);
        $this->assertEquals($other->id, $asset->fresh()->rtd_location_id);

        $this->undo($check, 'location')->assertOk()->assertJson(['done' => false]);

        $check->refresh();
        $this->assertEquals($this->room->id, $asset->fresh()->rtd_location_id);
        $this->assertNull($check->location_confirmed_at);
        $this->assertNotNull($check->status_confirmed_at, 'the status confirmation stays');
        $this->assertContains('Inventory reconciliation (December 2026): location confirmation undone.', $this->notes($asset));

        $this->undo($check, 'location')->assertStatus(422);
    }

    public function test_undo_puts_back_a_device_marked_missing()
    {
        $asset = $this->shelfAsset('SHELF-1');
        $missing = $this->pendingStatus('Missing');
        $this->startRound();
        $check = InventoryCheck::firstOrFail();
        $this->confirm($check, 'status', $missing->id, $this->active->id)->assertOk()->assertJson(['done' => true]);

        $this->undo($check, 'status')->assertOk()->assertJson(['done' => false]);

        $asset->refresh();
        $this->assertEquals($this->active->id, $asset->status_id);
        $this->assertEquals($this->room->id, $asset->rtd_location_id);
        $this->assertEquals($this->room->id, $asset->location_id);
    }

    public function test_undo_puts_back_the_staging_room()
    {
        $asset = $this->shelfAsset('SHELF-1');
        $item = $this->stagedItem($asset);
        $item->update(['storage_location_id' => $this->room->id]);
        $other = Location::factory()->create(['name' => 'Room B']);
        $this->startRound();
        $check = InventoryCheck::firstOrFail();
        $this->confirm($check, 'location', $other->id, $this->room->id)->assertOk();
        $this->assertEquals($other->id, $item->fresh()->storage_location_id);

        $this->undo($check, 'location')->assertOk();

        $this->assertEquals($this->room->id, $item->fresh()->storage_location_id);
    }

    public function test_undo_refuses_when_the_device_changed_since()
    {
        $asset = $this->shelfAsset('SHELF-1');
        $other = Location::factory()->create(['name' => 'Room B']);
        $third = Location::factory()->create(['name' => 'Room C']);
        $this->startRound();
        $check = InventoryCheck::firstOrFail();
        $this->confirm($check, 'location', $other->id, $this->room->id)->assertOk();
        Asset::whereKey($asset->id)->update(['rtd_location_id' => $third->id, 'location_id' => $third->id]);

        $this->undo($check, 'location')->assertStatus(422);

        $this->assertEquals($third->id, $asset->fresh()->rtd_location_id);
        $this->assertNotNull($check->fresh()->location_confirmed_at);
    }

    public function test_undo_of_a_plain_confirmation_only_reopens_it()
    {
        $asset = $this->shelfAsset('SHELF-1');
        $this->startRound();
        $check = InventoryCheck::firstOrFail();
        $this->confirm($check, 'status', $this->active->id, $this->active->id)->assertOk();
        // An unrelated edit since does not block an undo that changes nothing.
        Asset::whereKey($asset->id)->update(['rtd_location_id' => Location::factory()->create()->id]);

        $this->undo($check, 'status')->assertOk();

        $this->assertNull($check->fresh()->status_confirmed_at);
        $this->assertEquals($this->active->id, $asset->fresh()->status_id);
    }

    public function test_undo_of_the_same_monitor_gives_back_the_serial()
    {
        $held = Asset::factory()->create(['serial' => 'label-serial']);
        $this->reportDisplay('reported-serial', [$held->id])->assertOk();
        $check = InventoryCheck::where('kind', 'display')->firstOrFail();
        $this->actingAs($this->admin, 'web')->postJson(route('deployments.checks.same', $check), ['asset_id' => $held->id])->assertOk();

        $this->undo($check, 'display')->assertOk()->assertJson(['done' => false]);

        $this->assertSame('label-serial', $held->fresh()->serial);
        $this->assertNull($check->fresh()->asset_id);
    }

    public function test_a_closed_display_check_can_be_reopened()
    {
        $this->reportDisplay('reported-serial');
        $check = InventoryCheck::where('kind', 'display')->firstOrFail();
        $this->actingAs($this->admin, 'web')->postJson(route('deployments.checks.close', $check), ['notes' => 'Gone'])->assertOk();

        $this->undo($check, 'display')->assertOk()->assertJson(['done' => false]);
    }

    public function test_undo_works_over_the_api_and_every_button_asks_first()
    {
        $this->shelfAsset('SHELF-1');
        $this->startRound();
        $check = InventoryCheck::firstOrFail();

        $this->actingAs($this->admin, 'web')->get(route('deployments.storage.reconciliation'))
            ->assertOk()->assertSee('Confirm that the status of SHELF-1 is Active?');

        $this->confirm($check, 'status', $this->active->id, $this->active->id)->assertOk();
        $this->actingAsForApi($this->admin)->getJson(route('api.deployments.checks.index'))
            ->assertJsonPath('payload.rows.0.undoable', ['status']);
        $this->actingAs($this->admin, 'web')->get(route('deployments.storage.reconciliation'))
            ->assertSee('Undo the status confirmation for SHELF-1');

        $this->actingAsForApi($this->admin)->postJson(route('api.deployments.checks.undo', $check), ['field' => 'status'])->assertOk();
        $this->assertNull($check->fresh()->status_confirmed_at);
    }
}
