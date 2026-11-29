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
use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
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
    use DetectsConcurrencyErrors;

    public const KEY = OkayToPayFlow::LEASE;

    public const QUEUED = 'queued';

    public const HELD = 'held';

    public const SENT = 'sent';

    public const SENDING = 'sending';

    public const UNCERTAIN = 'uncertain';

    /**
     * Far longer than a send can take: the mail server has 30 seconds to
     * answer each step, and each lock wait is 50 seconds by default.
     */
    public const STUCK_AFTER_MINUTES = 60;

    /** Tries at a handoff that only lock problems have stopped. */
    private const HANDOFF_ATTEMPTS = 3;

    /** Whether the mailer has been called for the claims being handed off. */
    private bool $mailStarted = false;

    /** @var array<int, 'sent'|'failed'> how this pass's handoffs ended, by invoice */
    private array $outcomes = [];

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
    public function consider(OrderInvoice $invoice, bool $defer = true, bool $reconciled = false): void
    {
        OkayToPayHistory::protect($invoice);
        if (! $reconciled) {
            app(OkayToPayFlowEvidence::class)->reconcile($invoice);
        }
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
            $this->unlessClaimed($invoice, fn (OrderInvoice $current) => $this->hold($current,
                [trans('admin/purchase-orders/general.okp_reason_historical_settlement')]));

            return;
        }

        $flow = OkayToPayFlow::for($invoice);
        if (! $flow->forPurchases() && ! $flow->recipients()) {
            Log::warning('OK to pay: no recipients configured, invoice '.$invoice->invoice_number.' not queued.');

            return;
        }

        $flow->remember($invoice);
        app(OkayToPayInventoryReceipt::class)->acceptIfReady($invoice);
        $this->unlessClaimed($invoice, fn (OrderInvoice $current) => $this->queueOrHold($current, $flow, $defer));
    }

    /** Only under the order and invoice locks, on what is saved now. */
    private function queueOrHold(OrderInvoice $invoice, OkayToPayFlow $flow, bool $defer): void
    {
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
        return OkayToPayFlow::readingOnce(fn () => $this->settingsCover($invoice));
    }

    private function settingsCover(OrderInvoice $invoice): bool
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

    /**
     * Whether an invoice may not be newly approved because its order has no
     * account to say who pays. It could be a purchase, and with no account
     * none of the purchase checks would be made. This is only for approvals
     * and what edits do to them: it puts nothing in the purchase flow.
     */
    public function needsAccount(OrderInvoice $invoice): bool
    {
        return $this->purchaseSettingsCover($invoice) && blank($invoice->order?->funding_account);
    }

    /** Whether the purchase rules apply to approving this invoice, clear or not. */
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
        return OkayToPayFlow::readingOnce(fn () => $this->findMismatches($invoice, $requireAcceptance, $claim));
    }

    /** @return array<int, string> */
    private function findMismatches(OrderInvoice $invoice, bool $requireAcceptance, ?OkayToPayDelivery $claim): array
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
     * disputed, and remind the channel the day before a send. One invoice or
     * group that fails is logged and announced, and the rest carry on. It is
     * never sent because of that: the next pass checks it all again.
     *
     * @return array{sent: int, held: int, reminded: int, failed: int, stuck: int}
     *
     * @throws ClaimLockMissing
     */
    public function dispatchDue(): array
    {
        $counts = ['sent' => 0, 'held' => 0, 'reminded' => 0, 'failed' => 0, 'stuck' => 0];

        $on = collect(OkayToPayFlow::all())->first(fn (OkayToPayFlow $flow) => $flow->mode() !== 'off');

        // Once, before anything is tried. Each would fail on its own.
        if ($on && ! OkayToPayAcceptance::claimLockExists()) {
            $missing = new ClaimLockMissing;
            $this->alertOnce($on, 'claim-lock', 'missing', $missing->getMessage());

            throw $missing;
        }

        // Even with sending off: one may have been cut off before that.
        $this->flagStuckClaims($counts);
        if (! $on) {
            return $counts;
        }
        $this->clearAlert('claim-lock', 'missing');

        $invoices = OrderInvoice::query()
            ->whereIn('okp_status', [self::QUEUED, self::HELD])
            ->with(['order', 'items.item'])
            ->get();

        $level = DB::transactionLevel();
        $this->outcomes = [];
        $groups = [];
        foreach ($invoices as $invoice) {
            try {
                if (($key = $this->prepare($invoice, $counts)) !== null) {
                    $groups[$key] = ($groups[$key] ?? collect())->push($invoice);
                }
            } catch (ClaimLockMissing $e) {
                throw $e;
            } catch (\Throwable $e) {
                $counts['failed']++;
                $this->failed([$invoice->id], 'prepare', $e, $level);
            }
        }

        foreach ($groups as $group) {
            try {
                $group->count() > 1 ? $this->sendTogether($group) : $this->send($group->first());
            } catch (ClaimLockMissing $e) {
                throw $e;
            } catch (\Throwable $e) {
                $counts['failed'] += $group->count();
                $this->failed($group->pluck('id')->all(), 'send', $e, $level);

                continue;
            }

            foreach ($group as $invoice) {
                $outcome = $this->outcomes[$invoice->id] ?? null;
                if ($outcome !== null) {
                    // Settled by the handoff. If it was let go, it never
                    // reached the mail server, so its approval still stands.
                    $counts[$outcome]++;

                    continue;
                }
                try {
                    $this->clearUnsentApproval($invoice);
                } catch (\Throwable $e) {
                    $counts['failed']++;
                    $this->failed([$invoice->id], 'send', $e, $level);
                }
            }
        }

        return $counts;
    }

    /**
     * Bring one waiting invoice up to date.
     *
     * @param  array<string, int>  $counts
     * @return string|null the group it is ready to be sent with, if it is
     */
    private function prepare(OrderInvoice $invoice, array &$counts): ?string
    {
        app(OkayToPayFlowEvidence::class)->reconcile($invoice);
        $flow = OkayToPayFlow::for($invoice);
        if ($flow->mode() === 'off') {
            return null;
        }

        // A receiving action or corrected commercial facts may have released a held invoice.
        if ($invoice->okp_status === self::HELD) {
            $this->consider($invoice, reconciled: true);
        }

        return $this->unlessClaimed($invoice, function (OrderInvoice $current) use ($flow, &$counts) {
            return $this->decide($current, $flow, $counts);
        });
    }

    /**
     * Only under the order and invoice locks, on what is saved now.
     *
     * @param  array<string, int>  $counts
     */
    private function decide(OrderInvoice $invoice, OkayToPayFlow $flow, array &$counts): ?string
    {
        // An approval can release the wait, but never bypass receipt,
        // acceptance, ownership, dispute or monetary safety checks.
        if ($invoice->approval_status === 'approved') {
            return OkayToPayFlow::for($invoice)->groupKey($invoice);
        }

        if ($invoice->okp_status !== self::QUEUED) {
            return null;
        }

        if ($invoice->approval_status === 'disputed') {
            $this->hold($invoice, [trans('admin/purchase-orders/general.okp_reason_disputed')]);
            $counts['held']++;

            return null;
        }

        // Shown as held at once, not left queued for a send that cannot come.
        if ($flow->forPurchases() && $flow->invalidSettings() !== []) {
            $this->hold($invoice, $this->mismatches($invoice));
            $counts['held']++;

            return null;
        }

        if ($flow->mode() !== 'auto' || ! $invoice->okp_send_after) {
            return null;
        }

        if ($invoice->okp_send_after->isPast()) {
            // Re-checked at send time: a later invoice may have pushed
            // the order over its quote since this one was queued.
            $reasons = $this->mismatches($invoice);

            if ($reasons) {
                $this->hold($invoice, $reasons);
                $counts['held']++;

                return null;
            }

            return OkayToPayFlow::for($invoice)->groupKey($invoice);
        }

        if ($this->reviewed($flow) && ! $invoice->okp_reminded_at && $invoice->okp_send_after->lte(now()->addHours($this->reminderHours($flow)))) {
            $invoice->forceFill(['okp_reminded_at' => now()])->save();
            $this->announce($invoice, 'reminder', false);
            $counts['reminded']++;
        }

        return null;
    }

    /**
     * Change an invoice only while nothing has claimed or sent it. What to
     * change is worked out under the same locks as it is saved. Otherwise a
     * send that finished in between would be overwritten.
     *
     * A claim is looked for first as well, so that this does not wait for the
     * locks a send keeps while its mail goes.
     *
     * @template T
     *
     * @param  Closure(OrderInvoice): T  $change
     * @return T|null null if it is claimed, sent, or no longer there
     */
    private function unlessClaimed(OrderInvoice $invoice, Closure $change): mixed
    {
        if (OkayToPayDelivery::where('invoice_id', $invoice->id)->exists()) {
            return null;
        }

        return DB::transaction(function () use ($invoice, $change) {
            Order::whereKey($invoice->order_id)->lockForUpdate()->first();
            $current = OrderInvoice::whereKey($invoice->id)->lockForUpdate()->first();
            if (! $current || $current->okp_sent_at
                || in_array($current->okp_status, [self::SENDING, self::SENT, self::UNCERTAIN], true)
                || ($current->okp_status === null && $current->isApproved())
                || OkayToPayDelivery::where('invoice_id', $current->id)->exists()) {
                return null;
            }

            $result = $change($current);
            // The caller's copy is used after this, so it must not be older.
            $invoice->setRawAttributes($current->getAttributes(), true);
            $invoice->setRelations($current->getRelations() + $invoice->getRelations());

            return $result;
        });
    }

    /** An approval that did not lead to a send has to be given again. */
    private function clearUnsentApproval(OrderInvoice $invoice): void
    {
        $this->unlessClaimed($invoice, function (OrderInvoice $current) {
            if ($current->isApproved()) {
                $current->forceFill(['approval_status' => 'pending', 'approved_at' => null, 'approved_by' => null])->save();
            }
        });
    }

    /**
     * Record a failure so the pass can carry on, once nothing is left open
     * from a transaction that failed.
     *
     * @param  array<int, int>  $ids
     */
    private function failed(array $ids, string $step, \Throwable $e, int $level): void
    {
        if (DB::transactionLevel() > $level) {
            DB::rollBack($level);
        }

        foreach ($ids as $id) {
            Log::error("OK to pay: could not $step invoice $id: ".$e->getMessage(), ['exception' => $e]);
            $this->alertAboutInvoice($id, $step, $e::class.':'.$e->getCode(), trans('admin/purchase-orders/general.okp_alert_failed'));
        }
    }

    /**
     * Claims still "sending" long after any send could be running were cut
     * off, perhaps after the email went. Mark them uncertain and say so. They
     * are never sent again: that takes a person who knows what was received.
     *
     * A send keeps its order and invoice locked until it is done, so one that
     * is somehow still running is skipped, and checks this before it mails.
     *
     * @param  array<string, int>  $counts
     */
    private function flagStuckClaims(array &$counts): void
    {
        $stuck = OkayToPayDelivery::where('status', self::SENDING)
            ->where('claimed_at', '<', now()->subMinutes(self::STUCK_AFTER_MINUTES))->orderBy('id')->get();
        $level = DB::transactionLevel();

        foreach ($stuck as $delivery) {
            try {
                // Its invoice or order may have been deleted since.
                $orderId = OrderInvoice::whereKey($delivery->invoice_id)->value('order_id');
                $marked = DB::transaction(function () use ($delivery, $orderId) {
                    $orders = Order::withoutGlobalScopes()->whereKey($orderId);
                    $invoices = OrderInvoice::whereKey($delivery->invoice_id);
                    $order = (clone $orders)->lock('for update skip locked')->first();
                    $invoice = (clone $invoices)->lock('for update skip locked')->first();
                    if ((! $order && $orders->exists()) || (! $invoice && $invoices->exists())) {
                        return false;
                    }

                    return $this->markUncertain($delivery, $invoice, 'Interrupted while sending.');
                });
                if ($marked) {
                    $counts['stuck']++;
                    Log::error("OK to pay: claim {$delivery->id} for invoice {$delivery->invoice_id} was interrupted while sending. It is not known whether the email went.");
                    $this->alertAboutInvoice($delivery->invoice_id, 'stuck', 'uncertain', trans('admin/purchase-orders/general.okp_alert_stuck'));
                }
            } catch (\Throwable $e) {
                $counts['failed']++;
                $this->failed([$delivery->invoice_id], 'stuck', $e, $level);
            }
        }
    }

    /** Only from "sending", so this never overwrites an outcome that is known. */
    private function markUncertain(OkayToPayDelivery $delivery, ?OrderInvoice $invoice, string $error): bool
    {
        if (! OkayToPayDelivery::whereKey($delivery->id)->where('status', self::SENDING)
            ->update(['status' => self::UNCERTAIN, 'error' => mb_substr($error, 0, 1000)])) {
            return false;
        }

        $invoice?->forceFill([
            'okp_status' => self::UNCERTAIN,
            'okp_reasons' => [trans('admin/purchase-orders/general.okp_reason_delivery_reserved')],
            'approval_status' => 'pending',
            'approved_at' => null,
            'approved_by' => null,
        ])->save();

        return true;
    }

    private function alertAboutInvoice(int $id, string $step, string $problem, string $text): void
    {
        try {
            // Not its own card, which can be what failed.
            $invoice = OrderInvoice::with('order')->find($id);
            $this->alertOnce(OkayToPayFlow::for($invoice), "$step-$id", $problem, $text, $invoice->invoice_number ?? "#$id");
        } catch (\Throwable $e) {
            Log::error("OK to pay: could not announce a problem with invoice $id: ".$e->getMessage());
        }
    }

    /**
     * Post each problem at most once a day, or again after an hour if Teams
     * did not take it. The log has it every time.
     */
    private function alertOnce(OkayToPayFlow $flow, string $about, string $problem, string $text, ?string $subject = null): void
    {
        try {
            // By problem, so two that alternate are still two a day.
            $key = self::alertKey($about, $problem);
            if (! Cache::add($key, true, now()->addHour())) {
                return;
            }

            $title = trans('admin/purchase-orders/general.okp_alert_title').($subject === null ? '' : ' — '.$subject);
            $posted = $this->teams->send(TeamsCard::make($title)->accent('attention')->note($text)
                ->action(trans('admin/purchase-orders/general.okp_action_queue'), route('reports.procurement.invoice-approval', ['status' => 'all'])),
                $flow->channel(), $flow->key);
            if ($posted) {
                Cache::put($key, true, now()->addDay());
            }
        } catch (\Throwable $e) {
            Log::error('OK to pay: could not post an alert ('.$about.'): '.$e->getMessage());
        }
    }

    private static function alertKey(string $about, string $problem): string
    {
        return 'okp-alert:'.$about.':'.hash('sha256', $problem);
    }

    /** So the same problem is posted again if it comes back. */
    private function clearAlert(string $about, string $problem): void
    {
        try {
            Cache::forget(self::alertKey($about, $problem));
        } catch (\Throwable $e) {
            Log::warning('OK to pay: could not clear an alert ('.$about.'): '.$e->getMessage());
        }
    }

    /**
     * Claim it, commit the claim, then hand it off. A crash or an uncertain
     * answer from the mail server keeps the claim, and neither a webhook nor
     * an approval tries it again.
     */
    public function send(OrderInvoice $invoice): bool
    {
        $this->mustNotBeInTransaction();
        $claim = $this->reserve($invoice);
        if (! $claim) {
            return false;
        }

        $sent = $this->handOff([$claim], $claim[4]) === 1;
        $this->afterHandOff($claim[0], fn () => $invoice->refresh());

        return $sent;
    }

    public function sendTogether(Collection $invoices): int
    {
        $this->mustNotBeInTransaction();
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

        return $this->handOff($batch[0], $batch[1]);
    }

    /** The claim has to be committed, and its locks let go, before any mail. */
    private function mustNotBeInTransaction(): void
    {
        if (app('db.transactions')->callbackApplicableTransactions()->contains('connection', DB::connection()->getName())) {
            throw new \LogicException('An OK to pay cannot be sent inside a transaction.');
        }
    }

    /**
     * Send the one email for these committed claims.
     *
     * This locks only their order and invoices, and keeps them locked while
     * the email goes, so nothing else waits for the mail server. It does not
     * need the claim lock. Every rival takes that lock and then reads the
     * claims, so once these were committed under it, every later rival finds
     * them, under any identity that leads back to them. Nor are this order's
     * lines and shipments locked: the gaps beside them are other orders'.
     *
     * If something fails before the mail starts, it certainly did not go: a
     * lock problem is tried again, and after that the claims are let go for
     * the next pass. Once it starts, any failure leaves them uncertain. If
     * the process dies, they stay "sending" until flagStuckClaims().
     *
     * @param  array<int, array{OrderInvoice, OkayToPayDelivery, array<int, string>, array<int, string>, OkayToPayMail}>  $claims
     * @return int how many were sent
     */
    private function handOff(array $claims, OkayToPayMail $mail): int
    {
        $level = DB::transactionLevel();
        $this->mailStarted = false;

        for ($attempt = 1; ; $attempt++) {
            try {
                foreach ($claims as [$invoice]) {
                    app(OkayToPayFlowEvidence::class)->reconcile($invoice);
                }
                $sent = DB::transaction(fn () => $this->handOffLocked($claims, $mail));

                break;
            } catch (\Throwable $e) {
                if (DB::transactionLevel() > $level) {
                    DB::rollBack($level);
                }
                if (! $this->mailWasStarted() && $attempt < self::HANDOFF_ATTEMPTS && $this->causedByConcurrencyError($e)) {
                    continue;
                }
                $this->recover($claims, $this->mailWasStarted(), $e);

                return 0;
            }
        }

        if ($sent) {
            foreach ($claims as [$invoice]) {
                $this->outcomes[$invoice->id] = 'sent';
            }
            foreach ($claims as [$invoice]) {
                $this->afterHandOff($invoice, fn () => $this->announce($invoice->fresh(), 'sent', false));
            }
        }

        return $sent;
    }

    /** What happened is already saved, so nothing that fails now can change it. */
    private function afterHandOff(OrderInvoice $invoice, Closure $do): void
    {
        try {
            $do();
        } catch (\Throwable $e) {
            Log::warning("OK to pay: the result for invoice {$invoice->id} is saved, but reading or announcing it failed: ".$e->getMessage());
        }
    }

    /** Set by handOffLocked(), and kept when its transaction is rolled back. */
    private function mailWasStarted(): bool
    {
        return $this->mailStarted;
    }

    /** @param  array<int, array{OrderInvoice, OkayToPayDelivery, array<int, string>, array<int, string>, OkayToPayMail}>  $claims */
    private function handOffLocked(array $claims, OkayToPayMail $mail): int
    {
        Order::whereKey($claims[0][0]->order_id)->lockForUpdate()->first();
        // All of them before the first is checked: a change to a later one
        // made after that would otherwise go unseen. The first ordinary read
        // comes after these, so what it sees includes the latest commits.
        $invoices = OrderInvoice::whereKey(array_map(fn ($claim) => $claim[0]->id, $claims))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        // Flagged as stuck: that is final, however late this is.
        // Read again each time, as a try that was rolled back changed its copies.
        $deliveries = OkayToPayDelivery::whereKey(array_map(fn ($claim) => $claim[1]->id, $claims))
            ->where('status', self::SENDING)->get()->keyBy('id');
        if ($deliveries->count() !== count($claims)) {
            return 0;
        }
        $claims = array_map(fn ($claim) => [$claim[0], $deliveries[$claim[1]->id], $claim[2], $claim[3]], $claims);

        $blocked = [];
        foreach ($claims as [$claimed, $delivery, $to, $cc]) {
            $invoice = $invoices->get($claimed->id);
            $blocked = array_merge($blocked, $invoice
                ? $this->deliveryReasons($invoice, $delivery, $to, $cc)
                : [trans('admin/purchase-orders/general.okp_reason_ineligible')]);
        }
        if ($blocked) {
            $blocked = array_values(array_unique($blocked));
            foreach ($claims as [$claimed, $delivery]) {
                $delivery->forceFill(['status' => 'blocked', 'error' => implode(' ', $blocked)])->save();
                if ($invoice = $invoices->get($claimed->id)) {
                    $this->hold($invoice, $blocked);
                }
            }

            return 0;
        }

        [, , $to, $cc] = $claims[0];
        $this->mailStarted = true;
        try {
            Mail::to($to)->cc($cc)->send($mail);
        } catch (\Throwable $e) {
            Log::error('OK to pay: it is not known whether the email went for '.$this->numbers($claims).': '.$e->getMessage());
            foreach ($claims as [$claimed, $delivery]) {
                $this->markUncertain($delivery, $invoices->get($claimed->id), $e->getMessage());
                $this->outcomes[$claimed->id] = 'failed';
                $this->announce($invoices->get($claimed->id), 'held', false);
            }

            return 0;
        }

        foreach ($claims as [$claimed, $delivery]) {
            $delivery->forceFill(['status' => self::SENT, 'completed_at' => now()])->save();
            $invoice = $invoices->get($claimed->id);
            $invoice->forceFill([
                'okp_status' => self::SENT,
                'okp_sent_at' => now(),
                'okp_sent_to' => implode(', ', $to),
                'approval_status' => 'approved',
                'approved_at' => $invoice->approved_at ?? now(),
            ])->save();
        }

        return count($claims);
    }

    /**
     * Settle claims whose handoff failed and was rolled back. Let go only if
     * the mail certainly never started. If even this cannot be saved, say so
     * now. They stay "sending", and flagStuckClaims() finds them later.
     *
     * @param  array<int, array{OrderInvoice, OkayToPayDelivery, array<int, string>, array<int, string>, OkayToPayMail}>  $claims
     */
    private function recover(array $claims, bool $started, \Throwable $e): void
    {
        Log::error('OK to pay: the handoff failed '.($started ? 'after' : 'before').' the email was started for '
            .$this->numbers($claims).': '.$e->getMessage(), ['exception' => $e]);
        $level = DB::transactionLevel();
        $text = $started ? 'okp_alert_uncertain' : 'okp_alert_released';
        foreach ($claims as [$claimed]) {
            $this->outcomes[$claimed->id] = 'failed';
        }

        try {
            DB::transaction(function () use ($claims, $started, $e) {
                Order::whereKey($claims[0][0]->order_id)->lockForUpdate()->first();
                $invoices = OrderInvoice::whereKey(array_map(fn ($claim) => $claim[0]->id, $claims))
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                foreach ($claims as [$claimed, $delivery]) {
                    $invoice = $invoices->get($claimed->id);
                    if ($started) {
                        $this->markUncertain($delivery, $invoice, $e->getMessage());
                    } elseif (OkayToPayDelivery::whereKey($delivery->id)->where('status', self::SENDING)->delete()) {
                        $invoice?->forceFill(['okp_status' => self::QUEUED, 'okp_reasons' => null])->save();
                    }
                }
            }, self::HANDOFF_ATTEMPTS);
        } catch (\Throwable $again) {
            if (DB::transactionLevel() > $level) {
                DB::rollBack($level);
            }
            Log::critical('OK to pay: could not save that outcome, so these are still marked as sending: '
                .$this->numbers($claims).': '.$again->getMessage(), ['exception' => $again]);
            $text = 'okp_alert_unsaved';
        }

        foreach ($claims as [$claimed]) {
            $this->alertAboutInvoice($claimed->id, 'send', $text, trans('admin/purchase-orders/general.'.$text));
        }
    }

    /** @param  array<int, array{OrderInvoice, OkayToPayDelivery, array<int, string>, array<int, string>, OkayToPayMail}>  $claims */
    private function numbers(array $claims): string
    {
        return implode(', ', array_map(fn ($claim) => $claim[0]->invoice_number, $claims));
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
        // Everything is read afresh, but nothing more is locked: see handOff().
        $acceptance = app(OkayToPayAcceptance::class);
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
        $channel = $flow->channel();

        // Once any transaction has committed: posting takes as long as Teams
        // does, and others may be waiting for locks it holds.
        DB::afterCommit(function () use ($card, $channel, $flow, $invoice, $defer) {
            try {
                $defer
                    ? $this->teams->sendLater($card, $channel, $flow->key)
                    : $this->teams->send($card, $channel, $flow->key);
            } catch (\Throwable $e) {
                Log::warning('OK to pay card failed for invoice '.$invoice->invoice_number.': '.$e->getMessage());
            }
        });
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
