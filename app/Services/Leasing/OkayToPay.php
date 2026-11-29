<?php

namespace App\Services\Leasing;

use App\Mail\BaseMailable;
use App\Mail\OkayToPayBatchMail;
use App\Mail\OkayToPayMail;
use App\Models\Asset;
use App\Models\EmailTemplate;
use App\Models\OkayToPayDelivery;
use App\Models\Order;
use App\Models\OrderInvoice;
use App\Models\Supplier;
use App\Services\Settings\Preferences;
use App\Services\SupplierAccounts;
use App\Services\Teams\TeamsCard;
use App\Services\Teams\TeamsNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Tells whoever pays an invoice that it is OK to pay: the lessor for an order
 * on a lease account, our own accounts payable for one on a purchase account.
 * OkayToPayFlow decides which, and holds everything that differs.
 *
 * A vendor bills the lessor, not us, for equipment on a lease schedule, and
 * the lessor holds payment until we confirm the invoice. That confirmation
 * used to wait for the lessor's approval letter, arriving days later and
 * often chased more than once. Invoice matching is only the financial check:
 * a separately recorded receipt and satisfactory acceptance is mandatory
 * before the payment instruction can leave the system.
 *
 * Lifecycle, on order_invoices.okp_status:
 *   queued  the invoice matches its order; sends on the next scheduled pass,
 *           or when the review window ends if one is set (auto mode), or as
 *           soon as someone approves it in the queue
 *   held    something does not add up, or someone disputed it in the queue;
 *           sent only after the facts and current acceptance satisfy every gate
 *   sent    done, never sent twice
 *
 * A held invoice is always announced in Teams, on the channel set for it.
 * With a review window set, so are queued, a reminder in the last quarter of
 * the window, and sent; with none, a match goes out without a card.
 */
class OkayToPay
{
    public const KEY = OkayToPayFlow::LEASE;

    public const QUEUED = 'queued';

    public const HELD = 'held';

    public const SENT = 'sent';

    public const SENDING = 'sending';

    public const UNCERTAIN = 'uncertain';

    public function __construct(private readonly TeamsNotifier $teams) {}

    /**
     * One of the lease email's settings: Settings → Emails when an admin has set
     * it, otherwise the environment default in config/leasing.php.
     */
    public static function setting(string $name): mixed
    {
        return OkayToPayFlow::lease()->setting($name);
    }

    /**
     * The lessor this is for. Only its invoices are considered, and nobody
     * outside the university but this lessor may receive the email.
     */
    public static function lessor(): ?Supplier
    {
        $name = trim((string) self::setting('lessor'));

        return $name === '' ? null : Supplier::where('name', $name)->first();
    }

    /** The sending mode for this invoice's flow; the lease flow's without one. */
    public function mode(?OrderInvoice $invoice = null): string
    {
        return OkayToPayFlow::for($invoice)->mode();
    }

    /**
     * Queue or hold a freshly ingested invoice. Called after every ingest of
     * the invoice, so a re-posted webhook re-checks it without re-announcing
     * or moving its send time.
     */
    public function consider(OrderInvoice $invoice, bool $defer = true): void
    {
        OkayToPayHistory::protect($invoice);
        app(OkayToPayFlowEvidence::class)->reconcile($invoice);
        if ($this->mode($invoice) === 'off' || ! $this->applies($invoice) || $invoice->okp_status === self::SENT || OkayToPayDelivery::where('invoice_id', $invoice->id)->exists()) {
            return;
        }

        // Settled before this existed, or by hand: someone already attested
        // it, so re-sending the vendor's invoice must not re-send ours.
        if ($invoice->okp_status === null && $invoice->approval_status === 'approved') {
            return;
        }

        if (OkayToPayHistory::blocked($invoice)) {
            OkayToPayFlow::for($invoice)->remember($invoice);
            $this->hold($invoice, [trans('admin/purchase-orders/general.okp_reason_historical_settlement')]);

            return;
        }

        $flow = OkayToPayFlow::for($invoice);
        if (! $flow->forPurchases() && ! $flow->recipients()) {
            Log::warning('OK to pay: no recipients configured, invoice '.$invoice->invoice_number.' not queued.');

            return;
        }

        $flow->remember($invoice);
        app(OkayToPayInventoryReceipt::class)->acceptIfReady($invoice);
        $reasons = $this->mismatches($invoice);
        $before = [$invoice->okp_status, $invoice->okp_reasons];

        if ($reasons) {
            $invoice->forceFill(['okp_status' => self::HELD, 'okp_reasons' => $reasons, 'okp_send_after' => null]);
            if ($invoice->approval_status === 'approved') {
                $invoice->forceFill(['approval_status' => 'pending', 'approved_at' => null, 'approved_by' => null]);
            }
        } else {
            $invoice->forceFill([
                'okp_status' => self::QUEUED,
                'okp_reasons' => null,
                'okp_send_after' => $invoice->okp_send_after ?? now()->addHours($flow->reviewHours()),
            ]);
        }

        $invoice->save();

        if ($before !== [$invoice->okp_status, $invoice->okp_reasons]) {
            $this->announce($invoice, $invoice->okp_status === self::QUEUED ? 'queued' : 'held', $defer);
        }
    }

    /**
     * Whether this invoice needs an OK to pay: a regular invoice on an order
     * that is either funded from a lease account and placed on a schedule, or
     * a purchase. One order can never be both.
     */
    public function applies(OrderInvoice $invoice): bool
    {
        $order = $invoice->order;
        $flow = OkayToPayFlow::for($invoice);

        if ($flow->forPurchases()) {
            return $this->purchaseSettingsCover($invoice);
        }

        $from = (string) $flow->setting('invoices_from');

        if ($from === '' || ! $invoice->invoice_date || $invoice->invoice_date->lt(Carbon::parse($from)->startOfDay())) {
            return false;
        }

        // Another lessor's lease is not ours to sign off to this one. A
        // schedule whose lessor cannot be told is still considered, and held
        // by mismatches() so a person decides.
        $lessor = self::lessor();
        if (! $lessor || ! $order) {
            return false;
        }
        $owner = app(LessorGuard::class)->lessorForContract($order->lease_schedule);
        if ($owner && $owner->id !== $lessor->id) {
            return false;
        }

        return ! $invoice->isAdjustment()
            && filled($order->lease_schedule)
            && in_array($order->funding_account, Preferences::get('leasing.okp_funding_accounts'), true);
    }

    /**
     * Only whether the purchase settings cover an invoice with this date and
     * type. Nothing that has happened to it, such as accounts payable paying
     * it, takes it out: that would also take its approval out of the checks.
     * Those are for mismatches() to hold. Neither does a missing date or a
     * cutoff that cannot be read, since it may not be from before the cutoff.
     */
    private function purchaseSettingsCover(OrderInvoice $invoice): bool
    {
        $flow = OkayToPayFlow::purchase();

        return $flow->mode() !== 'off'
            && $flow->hasCutoff()
            && ! $invoice->isAdjustment()
            && ! ($invoice->invoice_date && $flow->cutoff() && $invoice->invoice_date->lt($flow->cutoff()));
    }

    /**
     * Whether an invoice may not be newly approved because its order shows
     * signs of being a purchase that something contradicts. It is sent by the
     * lease rules, if at all, and those may not check it. Otherwise adding
     * the contradiction would be a way to have it approved unchecked.
     */
    public function purchaseIsUnclear(OrderInvoice $invoice): bool
    {
        return $this->purchaseSettingsCover($invoice) && OkayToPayFlow::isUnclearPurchase($invoice->order);
    }

    /** Whether new approvals of this invoice get the purchase rules, clear or not. */
    public function coversPurchase(OrderInvoice $invoice): bool
    {
        return $this->purchaseSettingsCover($invoice)
            && (OkayToPayFlow::isPurchase($invoice->order) || OkayToPayFlow::isUnclearPurchase($invoice->order));
    }

    /**
     * Everything that stops the invoice going out on its own. Empty means it
     * matches its order. At handoff, pass the claim being handed off, so that
     * it alone is not taken for an earlier one.
     *
     * @return array<int, string>
     */
    public function mismatches(OrderInvoice $invoice, bool $requireAcceptance = true, ?OkayToPayDelivery $claim = null): array
    {
        $invoice->refresh()->load(['order.purchaseOrder', 'purchaseOrder', 'items.item']);
        $reasons = $requireAcceptance ? app(OkayToPayAcceptance::class)->reasons($invoice) : [];
        $order = $invoice->order;
        if (OkayToPayHistory::blocked($invoice)) {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_historical_settlement');
        }
        if ($invoice->approval_status === 'disputed') {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_disputed');
        }
        if (! $order || $order->status === 'cancelled') {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_order_cancelled');
        }

        if ($invoice->items->isEmpty()) {
            return array_merge($reasons, [trans('admin/purchase-orders/general.okp_reason_no_lines')]);
        }

        if (! $order) {
            return $reasons;
        }

        $flow = OkayToPayFlow::for($invoice);
        if ($flow->conflictsWith($invoice)) {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_other_flow');
        }
        $reasons = array_merge($reasons, $flow->forPurchases()
            ? $this->purchaseMismatches($invoice, $claim)
            : $this->leaseMismatches($order));

        if (! $order->supplier_id || blank($invoice->invoice_number)) {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_vendor_missing');
        } elseif (DB::table('order_invoices')->join('orders', 'orders.id', '=', 'order_invoices.order_id')
            ->where('orders.supplier_id', $order->supplier_id)
            ->where('order_invoices.id', '!=', $invoice->id)
            ->whereRaw('LOWER(TRIM(order_invoices.invoice_number)) = ?', [mb_strtolower(trim($invoice->invoice_number))])->exists()) {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_duplicate_invoice');
        }
        foreach (['subtotal', 'tax_gst', 'tax_pst', 'shipping', 'total'] as $field) {
            if ($invoice->$field === null || (float) $invoice->$field < 0) {
                $reasons[] = trans('admin/purchase-orders/general.okp_reason_amount_missing');
            }
        }
        if ((float) $invoice->total <= 0) {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_amount_missing');
        }

        if (abs($invoice->variance()) > 1.00) {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_variance', [
                'lines' => self::money($invoice->expectedSubtotal()),
                'subtotal' => self::money($invoice->subtotal),
            ]);
        }

        $sum = (float) $invoice->subtotal + (float) $invoice->tax_gst + (float) $invoice->tax_pst + (float) $invoice->shipping;
        if (abs($sum - (float) $invoice->total) > (float) Preferences::get('procurement.money_match_tolerance')) {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_total', [
                'total' => self::money($invoice->total),
                'sum' => self::money($sum),
            ]);
        }

        foreach ($invoice->items as $line) {
            if ($line->quantity < 1 || $line->unit_cost === null || $line->warranty_cost === null || (float) $line->unit_cost < 0 || (float) $line->warranty_cost < 0) {
                $reasons[] = trans('admin/purchase-orders/general.okp_reason_amount_missing');
            }
            if ($line->item_type !== Asset::class) {
                continue;
            }

            $asset = $line->item;

            if (! $asset instanceof Asset) {
                $reasons[] = trans('admin/purchase-orders/general.okp_reason_missing_asset', ['description' => $line->description ?: '#'.$line->item_id]);
            } elseif ($ownership = $flow->forPurchases() ? $this->purchaseAssetMismatch($asset) : $this->leaseAssetMismatch($asset)) {
                $reasons[] = $ownership;
            } elseif ($asset->status?->archived || $asset->decommission_date) {
                $reasons[] = trans('admin/purchase-orders/general.okp_reason_asset_withdrawn');
            } elseif (blank($asset->serial)) {
                $reasons[] = trans('admin/purchase-orders/general.okp_reason_no_serial', ['tag' => $asset->asset_tag]);
            }
        }

        if ($order->quote_total === null || ! $order->quote_confirmed_at) {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_no_quote', ['order' => $order->order_number]);
        } else {
            // Cumulative, because the order is billed across several
            // invoices: each one is fine only while the order as a whole
            // stays within what we accepted.
            $invoiced = (float) $order->invoices()
                ->whereNotIn('invoice_type', OrderInvoice::ADJUSTMENT_TYPES)
                ->sum('subtotal');

            if ($invoiced > (float) $order->quote_total + 1.00) {
                $reasons[] = trans('admin/purchase-orders/general.okp_reason_over_quote', [
                    'invoiced' => self::money($invoiced),
                    'quote' => self::money($order->quote_total),
                    'order' => $order->order_number,
                ]);
            }
        }

        return array_values(array_unique($reasons));
    }

    /**
     * Lease only: the schedule must belong to the lessor this is for.
     *
     * @return array<int, string>
     */
    private function leaseMismatches(Order $order): array
    {
        $lessor = self::lessor();
        $owner = app(LessorGuard::class)->lessorForContract($order->lease_schedule);

        return ! $lessor || ! $owner || $owner->id !== $lessor->id
            ? [trans('admin/purchase-orders/general.okp_reason_lessor_unknown', ['schedule' => $order->lease_schedule])]
            : [];
    }

    private function leaseAssetMismatch(Asset $asset): ?string
    {
        $lessor = self::lessor();

        return $lessor && $asset->lessor_id && (int) $asset->lessor_id !== (int) $lessor->id
            ? trans('admin/purchase-orders/general.okp_reason_asset_lessor', ['tag' => $asset->asset_tag])
            : null;
    }

    /**
     * Purchase only: there must be someone to tell, and a purchase order
     * record, since accounts payable works by its number and the vendor's
     * order number is no substitute. Sending approves the invoice, so it
     * meets the same conflict check as an approval by hand. Nothing already
     * claimed under any of its identities is claimed again.
     *
     * @return array<int, string>
     */
    private function purchaseMismatches(OrderInvoice $invoice, ?OkayToPayDelivery $claim): array
    {
        $reasons = array_map(
            fn (string $setting) => trans('admin/purchase-orders/general.okp_reason_invalid_setting', ['setting' => $setting]),
            OkayToPayFlow::purchase()->invalidSettings(),
        );

        if ($conflict = OkayToPayFlow::approvalConflict($invoice)) {
            $reasons[] = $conflict;
        }

        if (OkayToPayFlow::purchase()->recipients() === []) {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_no_recipient');
        }

        if ($reason = AccountsPayableState::of($invoice)->reason()) {
            $reasons[] = $reason;
        }

        $reasons = array_merge($reasons, $this->unknownPurchaseValues($invoice), $this->purchaseOrderMismatches($invoice));

        if (OkayToPayFlow::settledUnderAnyIdentity($invoice)) {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_historical_settlement');
        }

        if (OkayToPayFlow::claims($invoice)->contains(fn (OkayToPayDelivery $other) => $other->id !== $claim?->id)) {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_delivery_reserved');
        }

        return $reasons;
    }

    /**
     * Anything that is not a value known to be fine. Checking only for bad
     * ones would let through a value nobody has thought of.
     *
     * @return array<int, string>
     */
    private function unknownPurchaseValues(OrderInvoice $invoice): array
    {
        return array_map(fn ($key) => trans('admin/purchase-orders/general.'.$key), array_keys(array_filter([
            'okp_reason_unknown_order_status' => ! in_array($invoice->order?->status, Order::STATUSES, true),
            // New rows get "regular" and the vendor feed sends "standard".
            'okp_reason_unknown_invoice_type' => ! in_array($invoice->invoice_type, ['regular', 'standard'], true),
            'okp_reason_unknown_approval_status' => ! in_array($invoice->approval_status ?? 'pending', OrderInvoice::APPROVAL_STATUSES, true),
            'okp_reason_no_invoice_date' => $invoice->invoice_date === null,
            'okp_reason_purchase_account_unclear' => OkayToPayFlow::payerOf($invoice->order) !== OkayToPayFlow::PURCHASE,
        ])));
    }

    /**
     * The purchase order accounts payable would pay against must exist, be in
     * force, be with the order's vendor and cover every billed line. A line
     * that names no purchase order is taken to be on the invoice's.
     *
     * @return array<int, string>
     */
    private function purchaseOrderMismatches(OrderInvoice $invoice): array
    {
        $purchaseOrder = OkayToPayFlow::purchaseOrderFor($invoice);
        if (! $purchaseOrder || blank($purchaseOrder->po_number)) {
            return [trans('admin/purchase-orders/general.okp_reason_no_purchase_order')];
        }

        $reasons = [];
        $number = ['po' => $purchaseOrder->po_number];

        if (! in_array($purchaseOrder->status, ['open', 'amended'], true)) {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_po_not_in_force', $number);
        }

        if (! $purchaseOrder->supplier_id || (int) $purchaseOrder->supplier_id !== (int) $invoice->order?->supplier_id) {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_po_vendor', $number);
        }

        if ($invoice->items->contains(fn ($line) => $line->purchase_order_id && (int) $line->purchase_order_id !== (int) $purchaseOrder->id)) {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_po_line', $number);
        }

        return $reasons;
    }

    /**
     * A leased device is the lessor's to pay for, whatever its order says, and
     * one with no status cannot be shown to be in use.
     */
    private function purchaseAssetMismatch(Asset $asset): ?string
    {
        return match (true) {
            $asset->lessor_id || filled($asset->lease_contract_id) => trans('admin/purchase-orders/general.okp_reason_purchase_leased_asset', ['tag' => $asset->asset_tag]),
            ! $asset->status => trans('admin/purchase-orders/general.okp_reason_asset_no_status', ['tag' => $asset->asset_tag]),
            default => null,
        };
    }

    /**
     * The scheduled pass: send what is due or approved, hold what someone
     * disputed, and remind the channel the day before a send.
     *
     * @return array{sent: int, held: int, reminded: int}
     */
    public function dispatchDue(): array
    {
        $counts = ['sent' => 0, 'held' => 0, 'reminded' => 0];

        if (collect(OkayToPayFlow::all())->every(fn (OkayToPayFlow $flow) => $flow->mode() === 'off')) {
            return $counts;
        }

        $invoices = OrderInvoice::query()
            ->whereIn('okp_status', [self::QUEUED, self::HELD])
            ->with(['order', 'items.item'])
            ->get();

        $ready = collect();
        foreach ($invoices as $invoice) {
            app(OkayToPayFlowEvidence::class)->reconcile($invoice);
            $flow = OkayToPayFlow::for($invoice);
            if ($flow->mode() === 'off') {
                continue;
            }

            // A receiving action or corrected commercial facts may have released a held invoice.
            if ($invoice->okp_status === self::HELD) {
                $this->consider($invoice);
                $invoice->refresh();
            }
            // An approval can release the wait, but never bypass receipt,
            // acceptance, ownership, dispute or monetary safety checks.
            if ($invoice->approval_status === 'approved') {
                $ready->push($invoice);

                continue;
            }

            if ($invoice->okp_status !== self::QUEUED) {
                continue;
            }

            if ($invoice->approval_status === 'disputed') {
                $this->hold($invoice, [trans('admin/purchase-orders/general.okp_reason_disputed')]);
                $counts['held']++;

                continue;
            }

            // Shown as held at once, not left queued for a send that cannot come.
            if ($flow->forPurchases() && $flow->invalidSettings() !== []) {
                $this->hold($invoice, $this->mismatches($invoice));
                $counts['held']++;

                continue;
            }

            if ($flow->mode() !== 'auto' || ! $invoice->okp_send_after) {
                continue;
            }

            if ($invoice->okp_send_after->isPast()) {
                // Re-checked at send time: a later invoice may have pushed
                // the order over its quote since this one was queued.
                $reasons = $this->mismatches($invoice);

                if ($reasons) {
                    $this->hold($invoice, $reasons);
                    $counts['held']++;
                } else {
                    $ready->push($invoice);
                }

                continue;
            }

            if ($this->reviewed($flow) && ! $invoice->okp_reminded_at && $invoice->okp_send_after->lte(now()->addHours($this->reminderHours($flow)))) {
                $invoice->forceFill(['okp_reminded_at' => now()])->save();
                $this->announce($invoice, 'reminder', false);
                $counts['reminded']++;
            }
        }

        $groups = $ready->groupBy(fn (OrderInvoice $invoice) => OkayToPayFlow::for($invoice)->groupKey($invoice));
        foreach ($groups as $group) {
            $counts['sent'] += $group->count() > 1 ? $this->sendTogether($group) : (int) $this->send($group->first());
            foreach ($group as $invoice) {
                $invoice->refresh();
                if ($invoice->approval_status === 'approved' && $invoice->okp_status !== self::SENT) {
                    $invoice->forceFill(['approval_status' => 'pending', 'approved_at' => null, 'approved_by' => null])->save();
                }
            }
        }

        return $counts;
    }

    /**
     * Reserve once before touching the transport. A crash or uncertain SMTP
     * response keeps the reservation; neither a webhook nor approval retries it.
     */
    public function send(OrderInvoice $invoice): bool
    {
        $reservation = $this->reserve($invoice);
        if (! $reservation) {
            return false;
        }
        [$current, $delivery, $to, $cc, $mail] = $reservation;
        $sent = DB::transaction(function () use ($current, $delivery, $to, $cc, $mail) {
            Order::whereKey($current->order_id)->lockForUpdate()->first();
            $checked = OrderInvoice::whereKey($current->id)->lockForUpdate()->firstOrFail();
            $reasons = $this->deliveryReasons($checked, $delivery, $to, $cc);
            if ($reasons) {
                $delivery->forceFill(['status' => 'blocked', 'error' => implode(' ', $reasons)])->save();
                $this->hold($checked, $reasons);

                return false;
            }
            try {
                Mail::to($to)->cc($cc)->send($mail);
            } catch (\Throwable $e) {
                Log::error('OK to pay transport outcome uncertain for invoice '.$checked->invoice_number.': '.$e->getMessage());
                $delivery->forceFill(['status' => self::UNCERTAIN, 'error' => mb_substr($e->getMessage(), 0, 1000)])->save();
                $checked->forceFill([
                    'okp_status' => self::UNCERTAIN,
                    'okp_reasons' => [trans('admin/purchase-orders/general.okp_reason_delivery_reserved')],
                    'approval_status' => 'pending',
                    'approved_at' => null,
                    'approved_by' => null,
                ])->save();
                $this->announce($checked, 'held', false);

                return false;
            }
            $delivery->forceFill(['status' => self::SENT, 'completed_at' => now()])->save();
            $checked->forceFill([
                'okp_status' => self::SENT,
                'okp_sent_at' => now(),
                'okp_sent_to' => implode(', ', $to),
                'approval_status' => 'approved',
                'approved_at' => $checked->approved_at ?? now(),
            ])->save();

            return true;
        });
        $invoice->refresh();
        if ($sent) {
            $this->announce($invoice, 'sent', false);
        }

        return $sent;
    }

    public function sendTogether(Collection $invoices): int
    {
        if ($invoices->isEmpty()) {
            return 0;
        }
        if ($invoices->pluck('order_id')->unique()->count() !== 1) {
            throw new \InvalidArgumentException('Payment batches must belong to one order.');
        }
        if (OkayToPayFlow::mixesPurchaseOrders($invoices)) {
            throw new \InvalidArgumentException('Payment batches for a purchase must belong to one purchase order.');
        }
        $batch = DB::transaction(function () use ($invoices) {
            Order::whereKey($invoices->first()->order_id)->lockForUpdate()->first();
            OrderInvoice::whereKey($invoices->pluck('id')->all())->orderBy('id')->lockForUpdate()->get();
            $reservations = [];
            foreach ($invoices->sortBy('id') as $invoice) {
                if ($reservation = $this->reserve($invoice)) {
                    $reservations[] = $reservation;
                }
            }
            if ($reservations === []) {
                return null;
            }
            $mail = count($reservations) === 1 ? $reservations[0][4]
                : new OkayToPayBatchMail(collect($reservations)->map(fn ($row) => $row[0]));
            $payload = json_encode($mail->freeze(), JSON_THROW_ON_ERROR);
            foreach ($reservations as $row) {
                $row[1]->forceFill(['payload' => $payload, 'payload_digest' => hash('sha256', $payload)])->save();
            }

            return [$reservations, $mail];
        });
        if (! $batch) {
            return 0;
        }
        [$reservations, $mail] = $batch;
        $sent = DB::transaction(function () use ($reservations, $mail) {
            Order::whereKey($reservations[0][0]->order_id)->lockForUpdate()->first();
            // All of them before the first is checked: a change to a later
            // one made after that would otherwise go unseen.
            OrderInvoice::whereKey(array_map(fn ($row) => $row[0]->id, $reservations))->orderBy('id')->lockForUpdate()->get();
            $members = [];
            $blocked = [];
            foreach ($reservations as [$invoice, $delivery, $to, $cc]) {
                $current = OrderInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
                $reasons = $this->deliveryReasons($current, $delivery, $to, $cc);
                $members[] = [$current, $delivery];
                $blocked = array_merge($blocked, $reasons);
            }
            if ($blocked) {
                $blocked = array_values(array_unique($blocked));
                foreach ($members as [$current, $delivery]) {
                    $delivery->forceFill(['status' => 'blocked', 'error' => implode(' ', $blocked)])->save();
                    $this->hold($current, $blocked);
                }

                return 0;
            }
            try {
                Mail::to($reservations[0][2])->cc($reservations[0][3])->send($mail);
            } catch (\Throwable $exception) {
                Log::error('OK to pay grouped transport outcome uncertain: '.$exception->getMessage());
                foreach ($members as [$current, $delivery]) {
                    $delivery->forceFill(['status' => self::UNCERTAIN, 'error' => mb_substr($exception->getMessage(), 0, 1000)])->save();
                    $current->forceFill(['okp_status' => self::UNCERTAIN,
                        'okp_reasons' => [trans('admin/purchase-orders/general.okp_reason_delivery_reserved')],
                        'approval_status' => 'pending', 'approved_at' => null, 'approved_by' => null])->save();
                    $this->announce($current, 'held', false);
                }

                return 0;
            }
            foreach ($members as [$current, $delivery]) {
                $delivery->forceFill(['status' => self::SENT, 'completed_at' => now()])->save();
                $current->forceFill(['okp_status' => self::SENT, 'okp_sent_at' => now(),
                    'okp_sent_to' => implode(', ', $reservations[0][2]), 'approval_status' => 'approved',
                    'approved_at' => $current->approved_at ?? now()])->save();
            }

            return count($members);
        });
        if ($sent) {
            foreach ($reservations as $row) {
                $this->announce($row[0]->fresh(), 'sent', false);
            }
        }

        return $sent;
    }

    private function reserve(OrderInvoice $invoice): ?array
    {
        return DB::transaction(function () use ($invoice) {
            Order::whereKey($invoice->order_id)->lockForUpdate()->first();
            $current = OrderInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            // First, so every check below sees what is saved now.
            app(OkayToPayAcceptance::class)->lockFacts($current);
            if ($current->okp_status === self::SENT || $current->okp_sent_at
                || ($current->okp_status === null && $current->approval_status === 'approved') || OkayToPayDelivery::where('invoice_id', $current->id)->exists()) {
                return null;
            }
            Preferences::flush();
            SupplierAccounts::flush();
            app(LessorGuard::class)->forgetPrefixes();
            $flow = OkayToPayFlow::for($current);
            if (! in_array($current->okp_status, [self::QUEUED, self::HELD], true) || $flow->mode() === 'off' || ! $this->applies($current)) {
                $this->hold($current, [$flow->ineligibleReason()]);

                return null;
            }
            if (! $this->dueForSending($current)) {
                return null;
            }
            $flow->remember($current);
            $reasons = $this->mismatches($current);
            if ($reasons) {
                $this->hold($current, $reasons);

                return null;
            }
            $to = $flow->recipients();
            $cc = $flow->cc();
            $foreign = $flow->refused(array_merge($to, $cc));
            if (! $to || $foreign) {
                $this->hold($current, [! $to
                    ? trans('admin/purchase-orders/general.okp_reason_no_recipient')
                    : $flow->refusedReason($foreign)]);

                return null;
            }
            $evidence = app(OkayToPayAcceptance::class)->latest($current);
            BaseMailable::flushSubjectCache();
            $mail = new OkayToPayMail($current, flow: $flow);
            $payload = json_encode($mail->freeze(), JSON_THROW_ON_ERROR);
            $delivery = OkayToPayDelivery::create([
                'invoice_id' => $current->id,
                'invoice_key' => hash('sha256', $current->order->supplier_id."\n".mb_strtolower(trim($current->invoice_number))),
                'acceptance_id' => $evidence->id,
                'fingerprint' => $evidence->fingerprint,
                'flow' => $flow->key,
                'lessor_id' => $flow->lessorIdFor($current),
                'status' => self::SENDING,
                'recipients' => implode(', ', $to),
                'cc' => implode(', ', $cc),
                'payload' => $payload,
                'payload_digest' => hash('sha256', $payload),
                'routing_digest' => $this->routingDigest($flow),
                'claimed_at' => now(),
            ]);
            $current->forceFill(['okp_status' => self::SENDING, 'okp_reasons' => null])->save();

            // Materialize the mailable from the same checked facts before releasing
            // the reservation transaction; later edits cannot change its contents.
            return [$current, $delivery, $to, $cc, $mail];
        });
    }

    private function deliveryReasons(OrderInvoice $checked, OkayToPayDelivery $delivery, array $to, array $cc): array
    {
        $acceptance = app(OkayToPayAcceptance::class);
        $acceptance->lockFacts($checked);
        Preferences::flush();
        SupplierAccounts::flush();
        app(LessorGuard::class)->forgetPrefixes();
        $reasons = $this->mismatches($checked, claim: $delivery);
        $flow = OkayToPayFlow::for($checked);
        if ($delivery->flow !== $flow->key || $delivery->lessor_id !== $flow->lessorIdFor($checked)) {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_other_flow');
        }
        $currentTo = $flow->recipients();
        $currentCc = $flow->cc();
        if (! $this->dueForSending($checked, reserved: true) || $flow->mode() === 'off' || ! $this->applies($checked)
            || ! hash_equals($delivery->fingerprint, $acceptance->fingerprint($checked))
            || ! hash_equals($delivery->routing_digest, $this->routingDigest($flow))
            || $to !== $currentTo || $cc !== $currentCc) {
            $reasons[] = trans('admin/purchase-orders/general.okp_reason_acceptance_stale');
        }
        $foreign = $flow->refused(array_merge($currentTo, $currentCc));
        if ($foreign) {
            $reasons[] = $flow->refusedReason($foreign);
        }

        return $reasons;
    }

    private function dueForSending(OrderInvoice $invoice, bool $reserved = false): bool
    {
        return $invoice->approval_status === 'approved'
            || ($this->mode($invoice) === 'auto'
                && $invoice->okp_status === ($reserved ? self::SENDING : self::QUEUED)
                && $invoice->okp_send_after?->isPast());
    }

    private function routingDigest(OkayToPayFlow $flow): string
    {
        $template = EmailTemplate::forKey($flow->key);
        $lessor = $flow->lessor();

        return hash('sha256', json_encode([
            $flow->key,
            $flow->recipients(), $flow->configuredCc(),
            $flow->mode(), $flow->groupsByOrder(), $flow->setting('invoices_from'), $flow->setting('from_address'), $flow->setting('from_name'),
            $template?->subject, $template?->body,
            $lessor?->id, $lessor?->email, $lessor?->lease_emails, $lessor?->contract_prefixes,
            app(LessorGuard::class)->internalDomains(),
        ], JSON_THROW_ON_ERROR));
    }

    /** @param  array<int, string>  $reasons */
    private function hold(OrderInvoice $invoice, array $reasons): void
    {
        $state = ['okp_status' => self::HELD, 'okp_reasons' => $reasons];
        if ($invoice->approval_status === 'approved') {
            $state += ['approval_status' => 'pending', 'approved_at' => null, 'approved_by' => null];
        }
        $invoice->forceFill($state)->save();
        $this->announce($invoice, 'held', false);
    }

    /**
     * With no review window an invoice that matches simply goes, and the only
     * thing worth a card is one that did not: queued, reminder and sent cards
     * belong to the reviewed flow.
     */
    private function reviewed(OkayToPayFlow $flow): bool
    {
        return $flow->reviewHours() > 0;
    }

    /**
     * How close to its send time a queued invoice gets its reminder: the last
     * quarter of the window, so a one-day window nudges six hours out rather
     * than repeating the queued card the moment it is posted.
     */
    private function reminderHours(OkayToPayFlow $flow): int
    {
        return max(1, min(24, intdiv(max(1, $flow->reviewHours()), 4)));
    }

    /** The Teams channel the lease cards go to. */
    public function channel(): string
    {
        return OkayToPayFlow::lease()->channel();
    }

    /**
     * Post the card for a transition: queued, held, reminder or sent.
     */
    public function announce(OrderInvoice $invoice, string $event, bool $defer = true): void
    {
        $flow = OkayToPayFlow::for($invoice);
        if ($event !== 'held' && ! $this->reviewed($flow)) {
            return;
        }

        $card = $this->card($invoice, $event);

        try {
            $defer
                ? $this->teams->sendLater($card, $flow->channel(), $flow->key)
                : $this->teams->send($card, $flow->channel(), $flow->key);
        } catch (\Throwable $e) {
            Log::warning('OK to pay card failed for invoice '.$invoice->invoice_number.': '.$e->getMessage());
        }
    }

    public function card(OrderInvoice $invoice, string $event): TeamsCard
    {
        $invoice->loadMissing(['order.supplier', 'items.item']);
        $order = $invoice->order;
        $reference = OkayToPayFlow::for($invoice)->forPurchases()
            ? OkayToPayFlow::purchaseOrderFor($invoice)?->po_number
            : $order->lease_schedule;
        $when = $invoice->okp_send_after ? Carbon::parse($invoice->okp_send_after)->timezone(config('app.timezone')) : null;

        [$title, $accent] = match ($event) {
            'queued' => [trans('admin/purchase-orders/general.okp_card_queued'), 'accent'],
            'reminder' => [trans('admin/purchase-orders/general.okp_card_reminder'), 'warning'],
            'held' => [trans('admin/purchase-orders/general.okp_card_held'), 'attention'],
            default => [trans('admin/purchase-orders/general.okp_card_sent'), 'good'],
        };

        $serials = $invoice->items
            ->map(fn ($line) => $line->item instanceof Asset ? $line->item->serial : null)
            ->filter()
            ->unique()
            ->values();

        $card = TeamsCard::make($title.' — '.$invoice->invoice_number)
            ->accent($accent)
            ->subtitle(trim(($order->supplier->name ?? '').' · '.$reference, ' ·'))
            ->facts([
                trans('admin/purchase-orders/general.okp_fact_order') => $order->order_number,
                trans('admin/purchase-orders/general.okp_fact_invoice_date') => optional($invoice->invoice_date)->toDateString(),
                trans('admin/purchase-orders/general.okp_fact_total') => self::money($invoice->total).' (GST '.self::money($invoice->tax_gst).')',
                trans('admin/purchase-orders/general.okp_fact_serials') => $serials->isEmpty() ? null : $serials->implode(', '),
                trans('admin/purchase-orders/general.okp_fact_sends') => in_array($event, ['queued', 'reminder'], true) && $when
                    ? ($this->mode($invoice) === 'auto' ? $when->format('D M j, g:i A') : trans('admin/purchase-orders/general.okp_fact_sends_on_approval'))
                    : null,
                trans('admin/purchase-orders/general.okp_fact_sent_to') => $event === 'sent' ? $invoice->okp_sent_to : null,
            ]);

        if ($event === 'held' && $invoice->okp_reasons) {
            $card->note(implode("\n", array_map(fn ($r) => '• '.$r, (array) $invoice->okp_reasons)));
        } elseif (in_array($event, ['queued', 'reminder'], true)) {
            $card->note(trans('admin/purchase-orders/general.okp_card_review_note'));
        }

        return $card
            ->action(trans('admin/purchase-orders/general.okp_action_queue'), route('reports.procurement.invoice-approval', ['status' => 'all']))
            ->action(trans('admin/purchase-orders/general.okp_action_order'), route('orders.show', $order));
    }

    public static function money($value): string
    {
        return '$'.number_format((float) $value, 2);
    }
}
