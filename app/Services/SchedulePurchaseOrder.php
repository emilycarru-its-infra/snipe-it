<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PurchaseOrder;
use App\Models\StoreOrder;

/**
 * The purchase order a lease schedule already draws on.
 *
 * Every order placed on one lease schedule goes against the same blanket
 * purchase order, so once one order on the schedule carries it, the next
 * one does not have to wait for someone to attach it by hand. A schedule
 * whose orders are split across purchase orders answers nothing: which one
 * is a person's call.
 */
class SchedulePurchaseOrder
{
    public static function for(?string $schedule): ?PurchaseOrder
    {
        $schedule = trim((string) $schedule);

        if ($schedule === '') {
            return null;
        }

        $candidates = Order::where('lease_schedule', $schedule)->whereNotNull('purchase_order_id')
            ->pluck('purchase_order_id')
            ->merge(StoreOrder::where('lease_schedule', $schedule)->whereNotNull('purchase_order_id')->pluck('purchase_order_id'))
            ->unique()
            ->values();

        return $candidates->count() === 1 ? PurchaseOrder::find($candidates->first()) : null;
    }
}
