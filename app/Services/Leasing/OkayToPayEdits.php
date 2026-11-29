<?php

namespace App\Services\Leasing;

use App\Enums\ActionType;
use App\Models\Actionlog;
use App\Models\Order;
use App\Models\OrderInvoice;
use App\Models\OrderItem;
use App\Models\PurchaseOrder;
use Closure;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use WeakMap;

/**
 * What follows from editing an order, its invoices and lines, or their
 * purchase order.
 *
 * - An invoice's old and new vendor and number are kept, so that it and
 *   whatever takes its old ones can be told apart from two invoices.
 * - An approval that has not been sent is taken back when a fact changes, if
 *   the purchase rules cover the invoice before or after. Otherwise it could
 *   be approved outside them, unchecked, and then edited in. The exception is
 *   in onlyFillsInAccount().
 *
 * Only the approval is taken back. Records, claims, settlements and history
 * stay, so nothing that was blocked can be sent because of this.
 *
 * The models call this from save() and delete(), not from their events, so
 * saving quietly is covered too. A bulk update is not: wrap it in during().
 */
final class OkayToPayEdits
{
    /** The columns behind the facts below. Saving any other does no extra work. */
    private const WATCHED = [
        Order::class => ['funding_account', 'lease_schedule', 'supplier_id', 'purchase_order_id', 'company_id',
            'order_number', 'status', 'quote_number', 'quote_total', 'quote_confirmed_at'],
        OrderInvoice::class => ['invoice_number', 'invoice_date', 'invoice_type', 'purchase_order_id',
            'subtotal', 'tax_gst', 'tax_pst', 'shipping', 'total'],
        OrderItem::class => ['order_id', 'invoice_id', 'purchase_order_id', 'item_type', 'item_id', 'description',
            'quantity', 'unit_cost', 'warranty_cost'],
        // deleted_at is what restoring one changes.
        PurchaseOrder::class => ['po_number', 'supplier_id', 'status', 'deleted_at'],
    ];

    /**
     * How each invoice was when its outermost open transaction first touched
     * it, by that transaction. Forgotten when it ends, however it ends.
     *
     * @var WeakMap<DatabaseTransactionRecord, array<int, array{facts: array<string, mixed>, covered: bool}>>|null
     */
    private static ?WeakMap $first = null;

    /**
     * Save a model, with whatever follows from it or not at all.
     *
     * @template T
     *
     * @param  Closure(): T  $save
     * @return T
     */
    public static function saving(Order|OrderInvoice|OrderItem|PurchaseOrder $model, Closure $save): mixed
    {
        // Nothing can have been checked against a new one, except a line.
        $matters = $model->exists ? $model->isDirty(self::WATCHED[$model::class]) : $model instanceof OrderItem && $model->invoice_id;
        if (! $matters) {
            return DB::transaction($save);
        }

        $result = self::during(self::ordersOf($model), $save);

        // So a later save of this copy cannot put an approval back.
        if ($model instanceof OrderInvoice && $stored = OrderInvoice::find($model->getKey())) {
            foreach (['approval_status', 'approved_at', 'approved_by', 'okp_status', 'okp_reasons', 'okp_send_after'] as $field) {
                $model->setRawAttributes([$field => $stored->getRawOriginal($field)] + $model->getAttributes());
                $model->syncOriginalAttribute($field);
            }
        }

        return $result;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $delete
     * @return T
     */
    public static function deleting(OrderItem|PurchaseOrder $model, Closure $delete): mixed
    {
        return $model->exists && ($model instanceof PurchaseOrder || $model->invoice_id)
            ? self::during(self::ordersOf($model), $delete)
            : DB::transaction($delete);
    }

    /**
     * Make changes to these orders, or anything on them, by any means. What
     * is stored is read under lock before and after: a copy being saved may
     * have been loaded before someone else's approval.
     *
     * @template T
     *
     * @param  array<int, int>  $orderIds
     * @param  Closure(): T  $change
     * @return T
     */
    public static function during(array $orderIds, Closure $change): mixed
    {
        return DB::transaction(function () use ($orderIds, $change) {
            // Orders then invoices, in id order, as everywhere else.
            $before = self::stored($orderIds);
            $first = self::firstTouched($before);
            $result = $change();

            foreach (self::stored($orderIds) as $id => $after) {
                if (isset($before[$id])) {
                    self::changed($before[$id], $after, $first[$id] ?? null);
                }
            }

            return $result;
        });
    }

    /** @return array<int, int> */
    private static function ordersOf(Order|OrderInvoice|OrderItem|PurchaseOrder $model): array
    {
        $ids = match (true) {
            $model instanceof Order => [$model->getKey()],
            $model instanceof OrderInvoice => [$model->order_id, $model->getRawOriginal('order_id')],
            // The invoice a line leaves counts as much as the one it joins.
            $model instanceof OrderItem => [$model->order_id, $model->getRawOriginal('order_id'),
                ...DB::table('order_invoices')->whereIn('id', array_filter([$model->invoice_id, $model->getRawOriginal('invoice_id')]))->pluck('order_id')],
            $model instanceof PurchaseOrder => [
                ...DB::table('orders')->where('purchase_order_id', $model->getKey())->pluck('id'),
                ...DB::table('order_invoices')->where('purchase_order_id', $model->getKey())->pluck('order_id')],
        };

        return array_values(array_unique(array_map(intval(...), array_filter($ids))));
    }

    /**
     * Each invoice on these orders as stored now. The facts are only worked
     * out for one with an approval that could be taken back, whether or not
     * it is covered yet.
     *
     * @param  array<int, int>  $orderIds
     * @return array<int, array{invoice: OrderInvoice, key: ?string, facts: ?array<string, mixed>, covered: bool}>
     */
    private static function stored(array $orderIds): array
    {
        $orders = Order::withoutGlobalScopes()->whereIn('id', $orderIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $invoices = OrderInvoice::whereIn('order_id', $orderIds)->orderBy('id')->lockForUpdate()->get();

        $stored = [];
        foreach ($invoices as $invoice) {
            $order = $orders->get($invoice->order_id);
            $invoice->setRelation('order', $order);
            $stored[$invoice->id] = [
                'invoice' => $invoice,
                'key' => OkayToPayHistory::identityKey($order?->supplier_id, $invoice->invoice_number),
                'facts' => self::canBeTakenBack($invoice) ? self::facts($invoice, $order) : null,
                'covered' => app(OkayToPay::class)->coversPurchase($invoice),
            ];
        }

        return $stored;
    }

    /**
     * The earliest facts this transaction has for each invoice's approval. A
     * save inside it can look like a lone change when an earlier save in the
     * same transaction made another.
     *
     * @param  array<int, array{invoice: OrderInvoice, key: ?string, facts: ?array<string, mixed>, covered: bool}>  $stored
     * @return array<int, array{facts: array<string, mixed>, covered: bool}>
     */
    private static function firstTouched(array $stored): array
    {
        $transaction = app('db.transactions')->callbackApplicableTransactions()
            ->firstWhere('connection', DB::connection()->getName());
        if (! $transaction instanceof DatabaseTransactionRecord) {
            throw new \LogicException('OkayToPayEdits must run in a transaction.');
        }

        self::$first ??= new WeakMap;
        $first = self::$first[$transaction] ?? [];
        foreach ($stored as $id => $invoice) {
            if ($invoice['facts'] !== null) {
                $first[$id] ??= ['facts' => $invoice['facts'], 'covered' => $invoice['covered']];
            }
        }

        return self::$first[$transaction] = $first;
    }

    private static function canBeTakenBack(OrderInvoice $invoice): bool
    {
        return $invoice->isApproved()
            && $invoice->okp_status !== OkayToPay::SENT
            && $invoice->okp_sent_at === null
            && AccountsPayableState::of($invoice) !== AccountsPayableState::Settled;
    }

    /**
     * What a purchase is checked against, written so that values which mean
     * the same are the same. What receiving or setting up a device changes as
     * a matter of course is left out: the acceptance fingerprint covers it.
     *
     * @return array<string, mixed>
     */
    private static function facts(OrderInvoice $invoice, ?Order $order): array
    {
        $money = fn ($amount) => $amount === null ? null : number_format((float) $amount, 2, '.', '');

        // The invoice's own, else its order's. If it has its own, which one
        // the order has is not a fact about it.
        $purchaseOrders = PurchaseOrder::whereIn('id', array_filter([$invoice->purchase_order_id, $order?->purchase_order_id]))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $purchaseOrder = $purchaseOrders->get($invoice->purchase_order_id) ?? $purchaseOrders->get($order?->purchase_order_id);

        /** @var Collection<int, OrderItem> $lines */
        $lines = OrderItem::where('invoice_id', $invoice->id)->orderBy('id')->lockForUpdate()->get();

        return [
            'account' => trim((string) $order?->funding_account),
            'order' => [
                (string) $order?->lease_schedule, (int) $order?->supplier_id,
                (int) $order?->company_id, (string) $order?->order_number, $order?->status === 'cancelled',
                (string) $order?->quote_number, $money($order?->quote_total), $order?->quote_confirmed_at?->toDateTimeString(),
            ],
            'invoice' => [
                (string) $invoice->invoice_number, $invoice->invoice_date?->toDateString(),
                // The vendor feed says "standard" for what a form saves as "regular".
                $invoice->invoice_type === 'standard' ? 'regular' : $invoice->invoice_type,
                $money($invoice->subtotal), $money($invoice->tax_gst), $money($invoice->tax_pst),
                $money($invoice->shipping), $money($invoice->total),
            ],
            'purchase_order' => [$purchaseOrder?->id, $purchaseOrder?->po_number, $purchaseOrder?->status, $purchaseOrder?->supplier_id],
            'lines' => $lines->map(fn (OrderItem $line) => [
                // One that names no purchase order is on the invoice's.
                $line->id, (int) ($line->purchase_order_id ?: $purchaseOrder?->id),
                $line->item_type, (int) $line->item_id, (string) $line->description,
                (int) $line->quantity, $money($line->unit_cost), $money($line->warranty_cost),
            ])->all(),
        ];
    }

    /**
     * @param  array{invoice: OrderInvoice, key: ?string, facts: ?array<string, mixed>, covered: bool}  $before
     * @param  array{invoice: OrderInvoice, key: ?string, facts: ?array<string, mixed>, covered: bool}  $after
     * @param  array{facts: array<string, mixed>, covered: bool}|null  $first
     */
    private static function changed(array $before, array $after, ?array $first): void
    {
        $invoice = $after['invoice'];

        if ($before['key'] !== $after['key']) {
            OkayToPayFlow::keepIdentity($invoice->id, $before['key']);
            OkayToPayFlow::keepIdentity($invoice->id, $after['key']);
            OkayToPayFlow::follow($invoice);
        }

        // No facts on either side: not approved then, or nothing left now to
        // take back because it was sent, settled or taken back.
        if ($before['facts'] === null || $after['facts'] === null || $before['facts'] === $after['facts']) {
            return;
        }

        if (($before['covered'] || $after['covered'])
            && ! (self::onlyFillsInAccount($before, $after) && $first !== null && self::onlyFillsInAccount($first, $after))) {
            self::takeBack($invoice);
        }
    }

    /**
     * The one change that brings an invoice in and keeps its approval: its
     * blank account is filled in and no other fact changes, in this save or
     * the whole transaction. It is covered from then on, so the next change
     * takes the approval back. How blank accounts should be treated is still
     * to be decided, and ordinary approvals are given without one.
     *
     * Changes saved earlier, in their own transactions while the account was
     * blank, are not seen. Seeing them would take storing the facts each
     * approval was given for. An invoice this lets through can still never be
     * sent, because of the settlement saved when it was approved.
     *
     * @param  array{facts: array<string, mixed>|null, covered: bool}  $before
     * @param  array{facts: array<string, mixed>|null, covered: bool}  $after
     */
    private static function onlyFillsInAccount(array $before, array $after): bool
    {
        if ($before['covered'] || $before['facts'] === null || $after['facts'] === null) {
            return false;
        }

        return $before['facts']['account'] === ''
            && $after['facts']['account'] !== ''
            && Arr::except($before['facts'], 'account') === Arr::except($after['facts'], 'account');
    }

    private static function takeBack(OrderInvoice $invoice): void
    {
        // Its own event does this too, but not when saving quietly.
        OkayToPayHistory::protect($invoice, original: true);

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
