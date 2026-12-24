<?php

namespace Tests\Feature\Contracts\Api;

use App\Models\Contract;
use App\Models\User;
use Tests\TestCase;

class ContractAlertDatesTest extends TestCase
{
    public function test_contract_rows_carry_when_each_renewal_alert_was_sent(): void
    {
        $told = Contract::factory()->create(['last_renewal_alert_30d_at' => '2026-12-21 07:30:00']);
        Contract::factory()->create();

        $rows = collect($this->actingAsForApi(User::factory()->superuser()->create())
            ->getJson(route('api.contracts.index'))->assertOk()->json('rows'))->keyBy('id');

        $this->assertSame('2026-12-21 07:30:00', $rows[$told->id]['last_renewal_alert_30d_at']['datetime']);
        $this->assertNull($rows[$told->id]['last_renewal_alert_14d_at']);
        foreach ($rows->except($told->id) as $row) {
            foreach (['30d', '14d', 'expired'] as $window) {
                $this->assertArrayHasKey('last_renewal_alert_'.$window.'_at', $row);
                $this->assertNull($row['last_renewal_alert_'.$window.'_at']);
            }
        }
    }
}
