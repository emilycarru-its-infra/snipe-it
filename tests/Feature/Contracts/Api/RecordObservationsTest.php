<?php

namespace Tests\Feature\Contracts\Api;

use App\Models\Asset;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RecordObservationsTest extends TestCase
{
    private const BASE = '/api/v1/workflow-observations/';

    private function rows(User $user, string $family, int $total): array
    {
        return $this->actingAsForApi($user)->getJson(self::BASE.$family)
            ->assertOk()->assertJsonPath('total', $total)->json('rows');
    }

    public function test_budget_allocations_keep_exact_decimals_and_report_deleted_rows(): void
    {
        $author = User::factory()->create();
        $kept = DB::table('budget_allocations')->insertGetId(['fiscal_year' => 'FY27', 'area' => 'Example area',
            'amount' => '1234567.89', 'source' => 'forecast', 'description' => 'Example allocation',
            'effective_date' => '2026-04-01', 'created_by' => $author->id, 'created_at' => '2026-03-15 09:30:00', 'updated_at' => '2026-03-16 10:00:00']);
        $gone = DB::table('budget_allocations')->insertGetId(['fiscal_year' => 'FY27', 'amount' => '1.00', 'deleted_at' => '2026-03-20 00:00:00']);

        $rows = $this->rows(User::factory()->create(['permissions' => '{"procurement.view":"1"}']), 'budget-allocations', 2);

        $this->assertSame(['id' => (string) $kept, 'fiscal_year' => 'FY27', 'area' => 'Example area', 'amount' => '1234567.89',
            'source' => 'forecast', 'description' => 'Example allocation', 'effective_date' => '2026-04-01',
            'created_by' => (string) $author->id, 'created_at' => '2026-03-15 09:30:00', 'deleted_at' => null], $rows[0]);
        $this->assertSame((string) $gone, $rows[1]['id']);
        $this->assertSame('1.00', $rows[1]['amount']);
        $this->assertSame('2026-03-20 00:00:00', $rows[1]['deleted_at']);
    }

    public function test_store_orders_and_items_return_exactly_their_fields(): void
    {
        $requester = User::factory()->create();
        $order = DB::table('store_orders')->insertGetId(['user_id' => $requester->id, 'status' => 'quoted', 'program' => 'example',
            'quote_total' => '2499.9900', 'quote_expires_at' => '2026-06-30', 'shipped_at' => '2026-05-02 14:00:00', 'created_at' => '2026-05-01 08:00:00']);
        $item = DB::table('store_order_items')->insertGetId(['store_order_id' => $order, 'description' => 'Example laptop',
            'vendor_sku' => 'EXAMPLE-SKU-1', 'quantity' => 2, 'quoted_quantity' => 3, 'unit_cost' => '1249.9950', 'created_at' => '2026-05-01 08:00:00']);
        $reader = User::factory()->create(['permissions' => '{"orders.view":"1"}']);

        $orders = $this->rows($reader, 'store-orders', 1);
        $this->assertSame(['id', 'user_id', 'status', 'program', 'order_usage', 'location_id', 'refresh_asset_id', 'funding_account',
            'lease_schedule', 'gl_code', 'department_po_number', 'notes', 'decision_notes', 'decided_by', 'decided_at', 'requisition_id',
            'purchase_order_id', 'deployment_wave_id', 'vendor_sent_at', 'quote_number', 'quote_total', 'quote_expires_at',
            'quote_received_at', 'confirmed_at', 'tracking_number', 'shipped_at', 'arrived_at', 'created_at'], array_keys($orders[0]));
        $this->assertSame((string) $requester->id, $orders[0]['user_id']);
        $this->assertSame('2499.9900', $orders[0]['quote_total']);
        $this->assertSame('2026-06-30', $orders[0]['quote_expires_at']);
        $this->assertSame('2026-05-02 14:00:00', $orders[0]['shipped_at']);
        $this->assertNull($orders[0]['decided_by']);

        $this->assertSame([['id' => (string) $item, 'store_order_id' => (string) $order, 'catalog_item_id' => null,
            'description' => 'Example laptop', 'vendor_sku' => 'EXAMPLE-SKU-1', 'mfr_part_number' => null, 'quantity' => 2, 'quoted_quantity' => 3,
            'unit_cost' => '1249.9950', 'created_at' => '2026-05-01 08:00:00', 'parent_deleted' => false]], $this->rows($reader, 'store-order-items', 1));
    }

    public function test_requisitions_return_every_field_and_report_deleted_rows(): void
    {
        $author = User::factory()->create();
        $asset = Asset::factory()->create(['asset_tag' => 'EXAMPLE-REQ']);
        $kept = DB::table('requisitions')->insertGetId(['requisition_number' => 'EXAMPLE-R1', 'title' => 'Example laptops', 'status' => 'requisitioned',
            'fiscal_year' => 'FY27', 'capital_request_fy' => 'FY27', 'cost_center' => 'EX-1', 'funding_account' => 'lease_admin', 'default_gl_number' => 'EX-GL',
            'needed_by' => '2026-06-30', 'gst_rate' => '0.05000', 'pst_rate' => '0.07000', 'shipping' => '12.3400',
            'submitted_at' => '2026-05-02 09:00:00', 'requisitioned_at' => '2026-05-03 09:00:00', 'quote_number' => 'EXAMPLE-Q1',
            'quote_total' => '2499.99', 'quote_expires_at' => '2026-06-15', 'order_cc' => 'someone@example.test',
            'created_by' => $author->id, 'created_at' => '2026-05-01 08:00:00', 'updated_at' => '2026-05-03 09:00:00']);
        $gone = DB::table('requisitions')->insertGetId(['title' => 'Gone', 'deleted_at' => '2026-05-04 00:00:00']);
        $line = DB::table('requisition_items')->insertGetId(['requisition_id' => $kept, 'replaces_asset_id' => $asset->getKey(),
            'description' => 'Example laptop', 'gl_number' => 'EX-GL-2', 'quantity' => 2, 'quoted_quantity' => 3, 'unit_cost' => '1249.9950',
            'pst_applicable' => 0, 'sort_order' => 10, 'created_at' => '2026-05-01 08:00:00', 'updated_at' => '2026-05-01 08:00:00']);
        $reader = User::factory()->create(['permissions' => '{"orders.view":"1"}']);

        $rows = $this->rows($reader, 'requisitions', 2);
        // Every column the table has, so a column added later is not left out unnoticed.
        $this->assertEqualsCanonicalizing(DB::getSchemaBuilder()->getColumnListing('requisitions'), array_keys($rows[0]));
        $this->assertSame((string) $kept, $rows[0]['id']);
        $this->assertSame(['0.05000', '0.07000', '12.3400', '2499.99'],
            [$rows[0]['gst_rate'], $rows[0]['pst_rate'], $rows[0]['shipping'], $rows[0]['quote_total']]);
        $this->assertSame(['2026-06-30', '2026-05-02 09:00:00', '2026-06-15', (string) $author->id],
            [$rows[0]['needed_by'], $rows[0]['submitted_at'], $rows[0]['quote_expires_at'], $rows[0]['created_by']]);
        $this->assertSame([(string) $gone, '2026-05-04 00:00:00'], [$rows[1]['id'], $rows[1]['deleted_at']]);

        $lines = $this->rows($reader, 'requisition-items', 1);
        $this->assertEqualsCanonicalizing([...DB::getSchemaBuilder()->getColumnListing('requisition_items'), 'parent_deleted'], array_keys($lines[0]));
        $this->assertSame([(string) $line, (string) $kept, (string) $asset->getKey(), 2, 3, '1249.9950', false, 10, false],
            [$lines[0]['id'], $lines[0]['requisition_id'], $lines[0]['replaces_asset_id'], $lines[0]['quantity'], $lines[0]['quoted_quantity'],
                $lines[0]['unit_cost'], $lines[0]['pst_applicable'], $lines[0]['sort_order'], $lines[0]['parent_deleted']]);
    }

    /** The two families a requisition is read through, with nothing but the permission store orders use. */
    public function test_requisitions_are_read_only_and_need_the_order_permission(): void
    {
        $id = DB::table('requisitions')->insertGetId(['title' => 'Example', 'status' => 'draft']);
        DB::table('requisition_items')->insert(['requisition_id' => $id, 'description' => 'Example line']);
        $before = [DB::table('requisitions')->get()->toArray(), DB::table('requisition_items')->get()->toArray()];
        $reader = User::factory()->create(['permissions' => '{"orders.view":"1"}']);
        $stranger = User::factory()->create(['permissions' => '{"assets.view":"1","models.view":"1"}']);
        $admin = User::factory()->superuser()->create();

        foreach (['requisitions', 'requisition-items'] as $family) {
            $this->actingAsForApi($stranger)->getJson(self::BASE.$family)->assertForbidden();
            foreach (['postJson', 'putJson', 'patchJson', 'deleteJson'] as $write) {
                foreach ([self::BASE.$family, self::BASE.$family.'/'.$id] as $path) {
                    $status = $this->actingAsForApi($admin)->{$write}($path, ['title' => 'After', 'description' => 'After'])->status();
                    $this->assertContains($status, [404, 405], $write.' '.$path);
                }
            }
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->rows($reader, $family, 1);
            foreach (DB::getQueryLog() as $query) {
                $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace)\b.*requisition/i', $query['query']);
            }
            DB::disableQueryLog();
        }
        $this->assertEquals($before, [DB::table('requisitions')->get()->toArray(), DB::table('requisition_items')->get()->toArray()]);
    }

    public function test_requisitions_and_their_items_keep_company_scope(): void
    {
        $this->settings->enableMultipleFullCompanySupport();
        $companies = [Company::factory()->create(), Company::factory()->create()];
        $made = [];
        foreach ($companies as $company) {
            // A deleted requisition is as private as a live one.
            foreach ([null, '2026-01-01 00:00:00'] as $deleted) {
                $requisition = DB::table('requisitions')->insertGetId(['title' => 'Example', 'company_id' => $company->getKey(),
                    'internal_comments' => 'Comment of company '.$company->getKey(), 'deleted_at' => $deleted]);
                $item = DB::table('requisition_items')->insertGetId(['requisition_id' => $requisition,
                    'description' => 'Example line', 'notes' => 'Note of company '.$company->getKey()]);
                $made[$company->getKey()]['requisitions'][] = (string) $requisition;
                $made[$company->getKey()]['requisition-items'][] = (string) $item;
            }
        }
        $unowned = DB::table('requisitions')->insertGetId(['title' => 'No company']);
        DB::table('requisition_items')->insert(['requisition_id' => $unowned, 'description' => 'Example line']);

        foreach ([$companies, array_reverse($companies)] as [$own, $other]) {
            $reader = User::factory()->create(['company_id' => $own->getKey(), 'permissions' => '{"orders.view":"1"}']);
            foreach (['requisitions', 'requisition-items'] as $family) {
                // Only the reader's own: not the other company's, nor one with no company, as orders are scoped.
                $this->assertSame($made[$own->getKey()][$family], array_column($this->rows($reader, $family, 2), 'id'));
                $this->assertStringNotContainsString('of company '.$other->getKey().'"',
                    $this->actingAsForApi($reader)->getJson(self::BASE.$family)->getContent());
            }
        }
        foreach (['requisitions', 'requisition-items'] as $family) {
            $this->rows(User::factory()->superuser()->create(), $family, 5);
        }
        // Without full multiple company support every reader with the permission sees them all.
        $this->settings->disableMultipleFullCompanySupport();
        foreach (['requisitions', 'requisition-items'] as $family) {
            $this->rows($reader, $family, 5);
        }
    }

    public function test_deployment_items_mark_deleted_waves_and_keep_company_scope(): void
    {
        $this->settings->enableMultipleFullCompanySupport();
        $own = Company::factory()->create();
        $other = Company::factory()->create();
        $asset = Asset::factory()->create(['company_id' => $own->getKey(), 'asset_tag' => 'EXAMPLE-1']);
        $foreign = Asset::factory()->create(['company_id' => $other->getKey(), 'asset_tag' => 'EXAMPLE-2']);
        $wave = DB::table('deployment_waves')->insertGetId(['name' => 'Example wave', 'slug' => 'example-wave']);
        $retired = DB::table('deployment_waves')->insertGetId(['name' => 'Old wave', 'slug' => 'old-wave', 'deleted_at' => '2026-01-01 00:00:00']);
        $item = DB::table('deployment_items')->insertGetId(['wave_id' => $wave, 'asset_id' => $asset->getKey(), 'group_label' => 'Example group',
            'target_deploy_date' => '2026-08-15', 'deployed_at' => '2026-08-16 11:15:00', 'created_at' => '2026-07-01 00:00:00']);
        $unassigned = DB::table('deployment_items')->insertGetId(['wave_id' => $wave]);
        $orphaned = DB::table('deployment_items')->insertGetId(['wave_id' => $retired, 'asset_id' => $asset->getKey()]);
        DB::table('deployment_items')->insert(['wave_id' => $wave, 'asset_id' => $foreign->getKey()]);

        $reader = User::factory()->create(['company_id' => $own->getKey(), 'permissions' => '{"deployments.view":"1"}']);
        $rows = $this->rows($reader, 'deployment-items', 3);

        $this->assertSame([(string) $item, (string) $unassigned, (string) $orphaned], array_column($rows, 'id'));
        $this->assertSame([false, false, true], array_column($rows, 'parent_deleted'));
        $this->assertSame(['id' => (string) $item, 'wave_id' => (string) $wave, 'asset_id' => (string) $asset->getKey(),
            'replaces_asset_id' => null, 'order_item_id' => null, 'model_id' => null, 'stage_id' => null,
            'group_label' => 'Example group', 'assigned_user_id' => null, 'assigned_tech_id' => null, 'storage_location_id' => null,
            'target_deploy_date' => '2026-08-15', 'deployed_at' => '2026-08-16 11:15:00', 'notes' => null,
            'created_at' => '2026-07-01 00:00:00', 'parent_deleted' => false], $rows[0]);
        $waves = $this->rows($reader, 'deployment-waves', 2);
        $this->assertSame([null, '2026-01-01 00:00:00'], array_column($waves, 'deleted_at'));
    }

    public function test_maintenances_type_booleans_ints_and_costs(): void
    {
        $asset = Asset::factory()->create(['asset_tag' => 'EXAMPLE-3']);
        $kept = DB::table('maintenances')->insertGetId(['asset_id' => $asset->getKey(), 'asset_maintenance_type' => 'Repair',
            'name' => 'Example repair', 'is_warranty' => 1, 'start_date' => '2026-02-01', 'completion_date' => '2026-02-03',
            'asset_maintenance_time' => 2, 'cost' => '149.50', 'created_at' => '2026-02-01 12:00:00']);
        DB::table('maintenances')->insert(['asset_id' => $asset->getKey(), 'asset_maintenance_type' => 'Repair', 'name' => 'Gone',
            'is_warranty' => 0, 'start_date' => '2026-02-01', 'deleted_at' => '2026-02-02 00:00:00']);

        $rows = $this->rows(User::factory()->create(['permissions' => '{"assets.view":"1"}']), 'maintenances', 2);

        $this->assertSame(['id' => (string) $kept, 'asset_id' => (string) $asset->getKey(), 'supplier_id' => null,
            'asset_maintenance_type' => 'Repair', 'name' => 'Example repair', 'url' => null, 'is_warranty' => true,
            'start_date' => '2026-02-01', 'completion_date' => '2026-02-03', 'asset_maintenance_time' => 2, 'notes' => null,
            'cost' => '149.50', 'created_by' => null, 'created_at' => '2026-02-01 12:00:00', 'deleted_at' => null], $rows[0]);
        $this->assertFalse($rows[1]['is_warranty']);
        $this->assertSame('2026-02-02 00:00:00', $rows[1]['deleted_at']);
    }

    public function test_user_access_carries_only_sorted_group_ids_and_own_permissions(): void
    {
        $admin = User::factory()->superuser()->create();
        $member = User::factory()->create(['email' => 'member@example.test', 'permissions' => '{"assets.view":"1"}']);
        $gone = User::factory()->create(['email' => 'gone@example.test']);
        $high = DB::table('permission_groups')->insertGetId(['name' => 'Example high', 'permissions' => '{"admin":"1"}']);
        $low = DB::table('permission_groups')->insertGetId(['name' => 'Example low']);
        // Stored out of order; the observation lists ascending group ids.
        DB::table('users_groups')->insert([['user_id' => $member->id, 'group_id' => $low], ['user_id' => $member->id, 'group_id' => $high]]);
        $gone->delete();

        $rows = collect($this->rows($admin, 'user-access', User::count()))->keyBy('id');

        $this->assertArrayNotHasKey((string) $gone->id, $rows->all());
        $this->assertSame(['id' => (string) $member->id, 'group_ids' => $high.','.$low, 'permissions' => '{"assets.view":"1"}'],
            $rows[(string) $member->id]);
        $this->assertNull($rows[(string) $admin->id]['group_ids']);

        $groups = $this->rows($admin, 'permission-groups', 2);
        $this->assertSame(['id' => (string) $high, 'name' => 'Example high', 'permissions' => '{"admin":"1"}', 'notes' => null,
            'created_at' => null], $groups[0]);
    }

    public function test_action_logs_leave_out_excluded_columns_and_report_deleted_rows(): void
    {
        $actor = User::factory()->create();
        $kept = DB::table('action_logs')->insertGetId(['created_by' => $actor->id, 'action_type' => 'checkout', 'target_id' => 0,
            'target_type' => 'App\\Models\\User', 'item_type' => 'App\\Models\\Asset', 'item_id' => 7, 'quantity' => 1,
            'log_meta' => '{"name":{"old":"a","new":"b"}}', 'action_date' => '2026-03-01 10:00:00', 'action_source' => 'gui',
            'expected_checkin' => '2026-04-01', 'remote_ip' => '192.0.2.10', 'user_agent' => 'Example', 'filename' => 'example.pdf',
            'company_id' => 1, 'created_at' => '2026-03-01 10:00:01']);
        $gone = DB::table('action_logs')->insertGetId(['action_type' => 'delete', 'item_type' => 'App\\Models\\Asset', 'item_id' => 8,
            'deleted_at' => '2026-03-02 00:00:00']);

        $admin = User::factory()->superuser()->create();
        $all = DB::table('action_logs')->count();
        $rows = collect($this->rows($admin, 'action-logs', $all))->keyBy('id');

        $this->assertSame(['id' => (string) $kept, 'created_by' => (string) $actor->id, 'action_type' => 'checkout',
            'target_id' => null, 'target_type' => 'App\\Models\\User', 'location_id' => null, 'note' => null,
            'item_type' => 'App\\Models\\Asset', 'item_id' => '7', 'expected_checkin' => '2026-04-01', 'quantity' => 1,
            'log_meta' => '{"name":{"old":"a","new":"b"}}', 'action_date' => '2026-03-01 10:00:00', 'action_source' => 'gui',
            'created_at' => '2026-03-01 10:00:01', 'deleted_at' => null], $rows[(string) $kept]);
        $this->assertSame('2026-03-02 00:00:00', $rows[(string) $gone]['deleted_at']);
        $this->assertSame($all, $rows->count());
        $this->actingAsForApi($admin)
            ->getJson(self::BASE.'action-logs?offset=1000000')->assertOk();
    }

    public function test_admin_only_families_require_a_superuser_and_unknown_families_404(): void
    {
        $admin = User::factory()->create(['permissions' => '{"admin":"1"}']);
        foreach (['permission-groups', 'user-access', 'form-eligibility', 'action-logs'] as $family) {
            $this->actingAsForApi($admin)->getJson(self::BASE.$family)->assertForbidden();
        }
        $this->actingAsForApi($admin)->getJson(self::BASE.'deployment-types')->assertOk();
        $this->actingAsForApi(User::factory()->create(['permissions' => '{"assets.view":"1"}']))
            ->getJson(self::BASE.'deployment-types')->assertForbidden();
        foreach (['users', 'password-resets', 'oauth-clients'] as $family) {
            $this->actingAsForApi(User::factory()->superuser()->create())->getJson(self::BASE.$family)->assertNotFound();
        }
    }

    public function test_rows_page_in_id_order_within_bounds(): void
    {
        $ids = [];
        foreach (['charlie', 'alpha', 'bravo'] as $order => $need) {
            $ids[] = (string) DB::table('capital_request_lines')->insertGetId(['fiscal_year' => 'FY27', 'need' => 'Example '.$need,
                'quantity' => 3 - $order, 'unit_cost' => '0.10', 'sort_order' => $order]);
        }
        $this->actingAsForApi(User::factory()->create(['permissions' => '{"procurement.view":"1"}']));

        $first = $this->getJson(self::BASE.'capital-request-lines?limit=2')->assertOk()->assertJsonPath('total', 3)->json('rows');
        $second = $this->getJson(self::BASE.'capital-request-lines?limit=2&offset=2')->assertOk()->json('rows');
        $this->assertSame($ids, array_column([...$first, ...$second], 'id'));
        $this->assertSame(3, $first[0]['quantity']);
        $this->assertSame('0.10', $first[0]['unit_cost']);
        $this->getJson(self::BASE.'capital-request-lines?limit=101')->assertStatus(422);
        $this->getJson(self::BASE.'capital-request-lines?offset=100001')->assertStatus(422);
    }

    /** Each child family: its route, the read permission, and how to write a parent and a child. */
    public static function childFamilies(): array
    {
        return [
            'deployment items' => ['deployment-items', 'deployments.view', 'deployment_waves', 'deployment_items', 'wave_id'],
            'buyout quotes' => ['asset-buyout-quotes', 'deployments.view', 'asset_buyouts', 'asset_buyout_quotes', 'asset_buyout_id'],
            'pickup assets' => ['lease-pickup-assets', 'deployments.view', 'lease_pickups', 'lease_pickup_assets', 'lease_pickup_id'],
            'store order items' => ['store-order-items', 'orders.view', 'store_orders', 'store_order_items', 'store_order_id'],
            'requisition items' => ['requisition-items', 'orders.view', 'requisitions', 'requisition_items', 'requisition_id'],
        ];
    }

    #[DataProvider('childFamilies')]
    public function test_children_of_deleted_parents_are_marked_and_out_of_scope_parents_hidden(
        string $family, string $permission, string $parentTable, string $childTable, string $parentColumn
    ): void {
        $this->settings->enableMultipleFullCompanySupport();
        $own = Company::factory()->create();
        $other = Company::factory()->create();
        $asset = Asset::factory()->create(['company_id' => $own->getKey(), 'asset_tag' => 'EXAMPLE-OWN']);
        $foreign = Asset::factory()->create(['company_id' => $other->getKey(), 'asset_tag' => 'EXAMPLE-FOREIGN']);
        $parent = fn (array $values = []) => DB::table($parentTable)->insertGetId($values + [
            'deployment_waves' => ['name' => 'Example wave', 'slug' => 'example-'.uniqid()],
            'asset_buyouts' => ['asset_id' => $asset->getKey(), 'status' => 'requested'],
            'lease_pickups' => ['status' => 'requested'],
            'store_orders' => ['status' => 'submitted'],
            'requisitions' => ['title' => 'Example requisition', 'company_id' => $own->getKey()],
        ][$parentTable]);
        $child = fn (int $parentId) => DB::table($childTable)->insertGetId([$parentColumn => $parentId]
            + ($childTable === 'lease_pickup_assets' ? ['asset_id' => $asset->getKey()] : [])
            + ($childTable === 'requisition_items' ? ['description' => 'Example line'] : []));

        $visible = [$child($parent()) => false];
        if ($parentTable !== 'store_orders') {
            // A soft-deleted parent keeps its children in the history, marked.
            $visible[$child($parent(['deleted_at' => '2026-01-01 00:00:00']))] = true;
        }
        $hidden = [];
        if ($parentTable === 'asset_buyouts') {
            // The parent's own asset is in another company, so neither it nor its quotes show.
            $hidden[] = $child($parent(['asset_id' => $foreign->getKey()]));
        }
        if ($parentTable === 'requisitions') {
            $hidden[] = $child($parent(['company_id' => $other->getKey()]));
        }
        // A child whose parent row no longer exists has nothing to inherit visibility from.
        $hidden[] = $child(999999);

        $reader = User::factory()->create(['company_id' => $own->getKey(), 'permissions' => json_encode([$permission => '1'])]);
        $rows = $this->rows($reader, $family, count($visible));

        $this->assertSame(array_map('strval', array_keys($visible)), array_column($rows, 'id'));
        $this->assertSame(array_values($visible), array_column($rows, 'parent_deleted'));
        foreach ($hidden as $id) {
            $this->assertNotContains((string) $id, array_column($rows, 'id'));
        }
    }
}
