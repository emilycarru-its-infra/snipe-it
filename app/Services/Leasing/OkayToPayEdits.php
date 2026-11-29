<?php

namespace App\Services\Leasing;

use App\Enums\ActionType;
use App\Models\Actionlog;
use App\Models\Order;
use App\Models\OrderInvoice;
use Illuminate\Support\Facades\Auth;
use WeakMap;

/**
 * What follows from editing an order or invoice, whichever form, API, import
 * or vendor re-post made the edit. Order and OrderInvoice call this as they
 * are saved, inside the same transaction, so it is all kept or none of it is.
 *
 * - An invoice's old and new vendor and number are kept, so that it and
 *   whatever takes its old ones can be told apart from two invoices.
 * - An approval given to a purchase that has not been sent is taken back.
 *   It was for the facts as they were. This looks at both sides of the edit:
 *   otherwise one edit could take the invoice out of the checks to be
 *   approved, and another could bring it back.
 *
 * Only the approval is taken back. Records, claims, settlements and history
 * stay, so nothing that was blocked can be sent because of this.
 */
final class OkayToPayEdits
{
    private const ORDER = ['funding_account', 'lease_schedule', 'supplier_id'];

    private const INVOICE = ['invoice_number', 'invoice_date', 'invoice_type'];

    /** @var WeakMap<Order|OrderInvoice, Order|OrderInvoice>|null what was stored before each save */
    private static ?WeakMap $stored = null;

    /**
     * Keep what is stored now. Read under lock, not taken from the copy being
     * saved: that may have been loaded before someone else's approval.
     */
    public static function saving(Order|OrderInvoice $model): void
    {
        self::$stored ??= new WeakMap;
        unset(self::$stored[$model]);

        if (! $model->isDirty($model instanceof Order ? self::ORDER : self::INVOICE)) {
            return;
        }

        // The order first, as everywhere else that locks both.
        if ($model instanceof OrderInvoice) {
            self::order($model->order_id);
        }

        if ($stored = $model->newQueryWithoutScopes()->whereKey($model->getKey())->lockForUpdate()->first()) {
            self::$stored[$model] = $stored;
        }
    }

    public static function saved(Order|OrderInvoice $model): void
    {
        $before = self::$stored[$model] ?? null;
        if ($before === null) {
            return;
        }
        unset(self::$stored[$model]);

        if ($model instanceof Order && $before instanceof Order) {
            $after = self::order($model->id);
            foreach (OrderInvoice::where('order_id', $model->id)->orderBy('id')->lockForUpdate()->get() as $invoice) {
                self::edited($invoice, $before, $invoice, $after);
            }

            return;
        }

        if ($model instanceof OrderInvoice && $before instanceof OrderInvoice) {
            $order = self::order($model->order_id);
            $after = OrderInvoice::whereKey($model->id)->lockForUpdate()->firstOrFail();
            if (self::edited($before, $order, $after, $order)) {
                // So a later save of this copy cannot put the approval back.
                $model->forceFill($after->only(['approval_status', 'approved_at', 'approved_by', 'okp_status', 'okp_reasons', 'okp_send_after']));
            }
        }
    }

    private static function order(?int $id): ?Order
    {
        return Order::withoutGlobalScopes()->whereKey($id)->lockForUpdate()->first();
    }

    /** @return bool whether the approval was taken back */
    private static function edited(OrderInvoice $wasInvoice, ?Order $wasOrder, OrderInvoice $invoice, ?Order $order): bool
    {
        OkayToPayFlow::keepIdentity($invoice->id, OkayToPayHistory::identityKey($wasOrder?->supplier_id, $wasInvoice->invoice_number));
        OkayToPayFlow::keepIdentity($invoice->id, OkayToPayHistory::identityKey($order?->supplier_id, $invoice->invoice_number));
        OkayToPayFlow::follow($invoice);

        if (! $invoice->isApproved()
            || $invoice->okp_status === OkayToPay::SENT
            || $invoice->okp_sent_at !== null
            || AccountsPayableState::of($invoice) === AccountsPayableState::Settled
            || self::facts($wasInvoice, $wasOrder) === self::facts($invoice, $order)) {
            return false;
        }

        $okp = app(OkayToPay::class);
        $was = (clone $wasInvoice)->setRelation('order', $wasOrder);
        $is = (clone $invoice)->setRelation('order', $order);
        if (! $okp->coversPurchase($was) && ! $okp->coversPurchase($is)) {
            return false;
        }

        self::takeBack($invoice);

        return true;
    }

    /** @return array<int, mixed> the same for values that mean the same */
    private static function facts(OrderInvoice $invoice, ?Order $order): array
    {
        return [
            (string) $order?->funding_account,
            (string) $order?->lease_schedule,
            (int) $order?->supplier_id,
            (string) $invoice->invoice_number,
            $invoice->invoice_date?->toDateString(),
            // The vendor feed says "standard" for what a form saves as "regular".
            $invoice->invoice_type === 'standard' ? 'regular' : $invoice->invoice_type,
        ];
    }

    private static function takeBack(OrderInvoice $invoice): void
    {
        $meta = [
            'approval_status' => ['old' => 'approved', 'new' => 'pending'],
            'approved_at' => ['old' => $invoice->approved_at?->toDateTimeString(), 'new' => null],
            'approved_by' => ['old' => $invoice->approved_by, 'new' => null],
        ];

        $invoice->forceFill(['approval_status' => 'pending', 'approved_at' => null, 'approved_by' => null]);
        if ($invoice->okp_status === OkayToPay::QUEUED) {
            $invoice->forceFill([
                'okp_status' => OkayToPay::HELD,
                'okp_reasons' => [trans('admin/purchase-orders/general.okp_reason_edited')],
                'okp_send_after' => null,
            ]);
        }
        $invoice->save();

        $log = new Actionlog;
        $log->item_type = OrderInvoice::class;
        $log->item_id = $invoice->id;
        $log->target_type = Order::class;
        $log->target_id = $invoice->order_id;
        $log->setAttribute('created_by', Auth::id());
        $log->note = trans('admin/purchase-orders/general.okp_reason_edited');
        $log->log_meta = json_encode($meta);
        $log->logaction(ActionType::Update);
    }
}
