<?php

namespace App\Services\Leasing;

use App\Models\Actionlog;
use App\Models\Asset;
use App\Models\OkayToPayDelivery;
use App\Models\Order;
use App\Models\OrderInvoice;
use App\Models\OrderItem;
use App\Models\Setting;
use App\Models\User;
use App\Services\Settings\Preferences;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Authorized inventory actions supply receiving evidence, never imported status alone. */
class OkayToPayInventoryReceipt
{
    private const SOURCE = 'inventory-receipt-v1';

    /** A person confirming that every billed unit of a line with no device arrived. */
    private const LINE_SOURCE = 'inventory-line-receipt-v1';

    /**
     * Whether any flow takes receipt from inventory actions. The action is
     * recorded against the device, before it is known who pays its invoices.
     */
    public function enabled(): bool
    {
        return collect(OkayToPayFlow::all())
            ->contains(fn (OkayToPayFlow $flow) => $flow->setting('acceptance_mode') === 'inventory');
    }

    /** Whether this invoice's own flow takes receipt from inventory actions. */
    public function enabledFor(OrderInvoice $invoice): bool
    {
        return OkayToPayFlow::for($invoice)->setting('acceptance_mode') === 'inventory';
    }

    public function received(Asset $asset): bool
    {
        $ids = array_merge(
            Preferences::statusIds('status.store_journey.inventoried'),
            Preferences::statusIds('status.store_journey.provisioned'),
            Preferences::statusIds('status.agreement_handover'),
        );

        return in_array((int) $asset->status_id, $ids, true)
            && ! $asset->deleted_at && ! $asset->decommission_date && ! $asset->status?->archived;
    }

    public function invalidate(Asset $asset, bool $force = false): void
    {
        if (! $force && ! $asset->isDirty(['serial', 'status_id', 'company_id', 'lessor_id', 'lease_contract_id', 'decommission_date', 'deleted_at'])) {
            return;
        }
        if (! Actionlog::where('item_type', Asset::class)->where('item_id', $asset->id)
            ->where('log_meta', 'like', '%"'.self::SOURCE.'"%')->exists()) {
            return;
        }
        $log = new Actionlog;
        $log->forceFill([
            'item_type' => Asset::class, 'item_id' => $asset->id, 'created_by' => Auth::id(),
            'action_date' => now(), 'note' => 'Inventory receipt invalidated by equipment changes.',
            'log_meta' => json_encode([self::SOURCE => ['old' => null, 'new' => null]], JSON_THROW_ON_ERROR),
        ]);
        $log->logaction('update');
    }

    /** Called only for a status transition or a fresh checkout, after the asset save. */
    public function capture(Asset $asset): void
    {
        $actor = Auth::user();
        if (! $this->enabled() || $asset->imported || ! $actor instanceof User || ! $this->received($asset)
            || blank($asset->serial) || ! $this->canReceive($actor, $asset)) {
            return;
        }

        // Passport service keys and console/import jobs cannot attest on a person's behalf.
        if (! Auth::guard('web')->user()?->is($actor) && ! Auth::guard('oidc')->user()?->is($actor)) {
            return;
        }

        $log = new Actionlog;
        $log->forceFill([
            'item_type' => Asset::class,
            'item_id' => $asset->id,
            'created_by' => $actor->id,
            'action_date' => now(),
            'note' => 'Inventory receipt: equipment and its associated coverage received in good order.',
            'log_meta' => json_encode([self::SOURCE => ['old' => null, 'new' => $this->identity($asset)]], JSON_THROW_ON_ERROR),
        ]);
        if (! $log->logaction('update')) {
            return;
        }

        // Other lines of the invoice, and the enclosing checkout transaction, must finish first.
        defer(function () use ($asset) {
            $ids = OrderItem::where('item_type', Asset::class)->where('item_id', $asset->id)
                ->whereNotNull('invoice_id')->distinct()->pluck('invoice_id');
            foreach (OrderInvoice::whereIn('id', $ids)->get() as $invoice) {
                app(OkayToPay::class)->consider($invoice);
            }
        });
    }

    /**
     * Records that a person received every billed unit of an invoiced line
     * with no device behind it: an accessory, a cable, a fee. Being invoiced
     * marks such a line received on its own, which says nothing about what
     * arrived, so only this confirmation counts towards automatic receipt.
     * The record names the quantity and amounts it covered; any later change
     * to the line, or receiving it again, leaves it behind.
     */
    public function captureLine(OrderItem $line): void
    {
        $actor = Auth::user();
        if (! $this->enabled() || ! $actor instanceof User || $this->isDeviceLine($line)
            || ! $line->isReceived() || ! $line->invoice_id || ! $line->order_id
            || ! Gate::forUser($actor)->allows('update', Order::class)) {
            return;
        }

        // Passport service keys and console/import jobs cannot attest on a person's behalf.
        if (! Auth::guard('web')->user()?->is($actor) && ! Auth::guard('oidc')->user()?->is($actor)) {
            return;
        }

        $log = new Actionlog;
        $log->forceFill([
            'item_type' => Order::class,
            'item_id' => $line->order_id,
            'created_by' => $actor->id,
            'action_date' => now(),
            'note' => 'Inventory receipt: all '.(int) $line->quantity.' billed of "'.$line->description.'" received in good order.',
            'log_meta' => json_encode([self::LINE_SOURCE => [
                'line' => (int) $line->id, 'old' => null, 'new' => $this->lineIdentity($line),
            ]], JSON_THROW_ON_ERROR),
        ]);
        if (! $log->logaction('update')) {
            return;
        }

        $invoiceId = (int) $line->invoice_id;
        defer(function () use ($invoiceId) {
            if ($invoice = OrderInvoice::find($invoiceId)) {
                app(OkayToPay::class)->consider($invoice);
            }
        });
    }

    /** Whether a line still needs a person to confirm its receipt for automatic receipt to count it. */
    public function lineNeedsConfirmation(OrderItem $line): bool
    {
        if ($this->isDeviceLine($line) || ! $line->isReceived() || ! $line->invoice || ! $this->enabledFor($line->invoice)) {
            return false;
        }

        return $this->lineEvidence($line) === null;
    }

    /** Also runs on later invoice ingest, so separate coverage invoices reuse actual receipt. */
    public function acceptIfReady(OrderInvoice $invoice): void
    {
        if (! $this->enabledFor($invoice)) {
            return;
        }

        DB::transaction(function () use ($invoice) {
            Order::whereKey($invoice->order_id)->lockForUpdate()->first();
            $invoice = OrderInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            app(OkayToPayAcceptance::class)->lockFacts($invoice);
            $this->acceptLocked($invoice);
        });
    }

    private function acceptLocked(OrderInvoice $invoice): void
    {
        if (OkayToPayDelivery::where('invoice_id', $invoice->id)->exists()) {
            return;
        }

        $acceptance = app(OkayToPayAcceptance::class);
        $latest = $acceptance->latest($invoice);
        if ($latest && ($latest->decision !== 'accept'
            || ! str_starts_with((string) $latest->acceptance_reference, self::SOURCE.':')
            || $acceptance->reasons($invoice) === [])) {
            // Revocations and stale manual decisions need a person; never silently replace them.
            return;
        }

        $okayToPay = app(OkayToPay::class);
        if ($okayToPay->mismatches($invoice, requireAcceptance: false)) {
            return;
        }

        $evidence = [];
        $serials = [];
        foreach ($invoice->items as $line) {
            if (! $this->isDeviceLine($line)) {
                // No device to look at: a person must have received every billed unit.
                $log = $this->lineEvidence($line);
                if (! $log || ! $this->actorMayAttest($log->adminuser, $invoice, fn (User $actor) => Gate::forUser($actor)->allows('update', Order::class))) {
                    return;
                }
                $evidence[$log->id] = $log;

                continue;
            }

            $asset = $line->item;
            if (! $asset instanceof Asset || (int) $line->quantity !== 1 || ! $this->received($asset)) {
                return;
            }
            // Hardware cannot count the same serial twice. A separate coverage line may reuse it.
            if (! $line->isSoftCostOnly()) {
                if (in_array($asset->serial, $serials, true)) {
                    return;
                }
                $serials[] = $asset->serial;
            }

            $log = Actionlog::where('item_type', Asset::class)->where('item_id', $asset->id)
                ->where('log_meta', 'like', '%"'.self::SOURCE.'"%')->latest('id')->first();
            $facts = $log ? (json_decode($log->log_meta, true)[self::SOURCE]['new'] ?? null) : null;
            if ($facts !== $this->identity($asset)
                || ! $this->actorMayAttest($log?->adminuser, $invoice, fn (User $actor) => $this->canReceive($actor, $asset))) {
                return;
            }
            $evidence[$log->id] = $log;
        }
        if ($evidence === []) {
            return;
        }

        $ids = implode(',', array_keys($evidence));
        $reference = strlen($ids) <= 800 ? 'action logs '.$ids
            : count($evidence).' action logs retained in acceptance snapshot; SHA-256 '.hash('sha256', $ids);
        $actor = end($evidence)->adminuser;
        // The ordinary acceptance service supplies locking, version checks, history protection,
        // an immutable invoice snapshot and the normal queue transition. It sends no mail here.
        $acceptance->record($invoice, $actor, [
            'decision' => 'accept',
            'fingerprint' => $acceptance->fingerprint($invoice),
            'expected_acceptance_id' => $latest?->id,
            'received_in_full' => true,
            'satisfactory' => true,
            'receipt_reference' => self::SOURCE.': '.$reference,
            'acceptance_reference' => self::SOURCE.': inventoried, provisioned or active in good order; '.$reference,
        ], array_keys($evidence));
    }

    /** Lines linked to an asset keep the device rule; everything else needs a person's confirmation. */
    private function isDeviceLine(OrderItem $line): bool
    {
        return $line->item_type === Asset::class;
    }

    /** The latest confirmation for this line, only while it still matches the line as it stands. */
    private function lineEvidence(OrderItem $line): ?Actionlog
    {
        if (! $line->isReceived() || ! $line->order_id) {
            return null;
        }

        $log = Actionlog::where('item_type', Order::class)->where('item_id', $line->order_id)
            ->where('log_meta', 'like', '%"'.self::LINE_SOURCE.'"%')->orderByDesc('id')->get()
            ->first(fn (Actionlog $log) => (int) (json_decode($log->log_meta, true)[self::LINE_SOURCE]['line'] ?? 0) === (int) $line->id);
        $facts = $log ? (json_decode($log->log_meta, true)[self::LINE_SOURCE]['new'] ?? null) : null;

        return $facts !== null && $facts === $this->lineIdentity($line) ? $log : null;
    }

    private function lineIdentity(OrderItem $line): array
    {
        return [
            'invoice_id' => (int) $line->invoice_id,
            'item_type' => $line->item_type,
            'item_id' => $line->item_id === null ? null : (int) $line->item_id,
            'description' => (string) $line->description,
            'quantity' => (int) $line->quantity,
            'unit_cost' => number_format((float) $line->unit_cost, 2, '.', ''),
            'warranty_cost' => number_format((float) $line->warranty_cost, 2, '.', ''),
            'received_at' => $line->received_at?->format('Y-m-d H:i:s'),
        ];
    }

    private function actorMayAttest(?User $actor, OrderInvoice $invoice, callable $allowed): bool
    {
        return $actor instanceof User && ! $actor->deleted_at && $actor->activated && $allowed($actor)
            && ! ((Setting::getSettings()?->full_multiple_companies_support == '1')
                && $actor->company_id !== null && ! $actor->isSuperUser()
                && (int) $actor->company_id !== (int) $invoice->order->company_id);
    }

    private function identity(Asset $asset): array
    {
        return [
            'serial' => (string) $asset->serial,
            'status_id' => (int) $asset->status_id,
            'company_id' => $asset->company_id,
            'lessor_id' => $asset->lessor_id,
            'lease_contract_id' => $asset->lease_contract_id,
        ];
    }

    private function canReceive(User $actor, Asset $asset): bool
    {
        return Gate::forUser($actor)->allows('update', $asset)
            || Gate::forUser($actor)->allows('checkout', $asset);
    }
}
