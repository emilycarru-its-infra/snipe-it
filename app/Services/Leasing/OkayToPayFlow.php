<?php

namespace App\Services\Leasing;

use App\Models\EmailTemplate;
use App\Models\OkayToPayFlowRecord;
use App\Models\Order;
use App\Models\OrderInvoice;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Services\Settings\Preferences;
use App\Services\SupplierAccounts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who pays an invoice, and so who is told it is OK to pay.
 *
 * A lease invoice is paid by the lessor; a purchase invoice is paid by our
 * own accounts payable. Both go through the one OkayToPay engine. This holds
 * only what differs: the settings each reads and who each may email. Neither
 * ever falls back to the other's settings.
 */
final class OkayToPayFlow
{
    public const LEASE = 'procurement.okay_to_pay';

    public const PURCHASE = 'procurement.okay_to_pay_purchase';

    private function __construct(public readonly string $key, private readonly string $config) {}

    public static function lease(): self
    {
        return new self(self::LEASE, 'leasing.okp_');
    }

    public static function purchase(): self
    {
        return new self(self::PURCHASE, 'leasing.purchase_okp_');
    }

    /** @return array<int, self> */
    public static function all(): array
    {
        return [self::lease(), self::purchase()];
    }

    /**
     * The flow whose rules an invoice is held to. Only a clear purchase the
     * lease flow has never handled gets the purchase rules; anything else,
     * unclear included, keeps the lease rules. Pass the order when a fresher
     * copy than the invoice's own is at hand.
     */
    public static function for(?OrderInvoice $invoice, ?Order $order = null): self
    {
        $order ??= $invoice?->order;

        return $invoice && self::isPurchase($order) && ! self::handled($invoice, $order)->where('flow', self::LEASE)->exists()
            ? self::purchase()
            : self::lease();
    }

    /**
     * The payer the order alone points to, whatever has been recorded.
     * for() answers with the lease rules once the lease flow has handled an
     * invoice, so its answer can never disagree with a lease record. Checking
     * for a conflict has to start from here instead.
     */
    public static function fromOrder(?Order $order): self
    {
        return self::isPurchase($order) ? self::purchase() : self::lease();
    }

    /**
     * Whether the order points to one payer and the other flow has already
     * handled this invoice, or its vendor and number. Holds whatever either
     * flow's settings are now.
     */
    public static function handledForOtherPayer(OrderInvoice $invoice): bool
    {
        return self::fromOrder($invoice->order)->conflictsWith($invoice);
    }

    /**
     * Keep which flow handled this invoice, under its present identity. A
     * flow never claims an invoice the other has already handled.
     */
    public function remember(OrderInvoice $invoice): void
    {
        if ($this->conflictsWith($invoice)) {
            return;
        }

        OkayToPayFlowRecord::query()->insertOrIgnore([
            'invoice_id' => $invoice->getKey(),
            'invoice_key' => (string) OkayToPayHistory::identityKey($invoice->order?->supplier_id, $invoice->invoice_number),
            'flow' => $this->key,
            'created_at' => now(),
        ]);
    }

    /**
     * Whether the other flow has handled this invoice, or any invoice with
     * the same vendor and number. Permanent: one payer may already have been
     * told, so the other must never be.
     */
    public function conflictsWith(OrderInvoice $invoice): bool
    {
        return self::handled($invoice, $invoice->order)->where('flow', '!=', $this->key)->exists();
    }

    /** @return Builder<OkayToPayFlowRecord> */
    private static function handled(OrderInvoice $invoice, ?Order $order): Builder
    {
        $key = OkayToPayHistory::identityKey($order?->supplier_id, $invoice->invoice_number);

        return OkayToPayFlowRecord::query()->where(function ($query) use ($invoice, $key) {
            $query->where('invoice_id', $invoice->getKey() ?? 0);
            if ($key !== null) {
                $query->orWhere('invoice_key', $key);
            }
        });
    }

    /**
     * Whether we pay for this order ourselves. Its account must be on the
     * purchase list, not on the lease list (which wins any overlap), and one
     * SupplierAccounts knows as a purchase not billed to a lessor; and the
     * order must be on no lease schedule. Blank, unknown or retired accounts
     * are not purchases.
     */
    public static function isPurchase(?Order $order): bool
    {
        $account = SupplierAccounts::find($order?->funding_account);

        return $order !== null
            && $account !== null
            && in_array($order->funding_account, Preferences::get('leasing.purchase_okp_funding_accounts'), true)
            && $account['kind'] === 'purchase'
            && ! SupplierAccounts::needsSchedule($order->funding_account)
            && blank($order->lease_schedule)
            && ! in_array($order->funding_account, Preferences::get('leasing.okp_funding_accounts'), true);
    }

    /** The purchase order an invoice is charged to: its own, else its order's. */
    public static function purchaseOrderFor(OrderInvoice $invoice): ?PurchaseOrder
    {
        return $invoice->purchaseOrder ?: $invoice->order?->purchaseOrder;
    }

    public function forPurchases(): bool
    {
        return $this->key === self::PURCHASE;
    }

    /** What an admin saved in Settings → Emails, else the deployment default. */
    public function setting(string $name): mixed
    {
        return EmailTemplate::optionFor($this->key, $name, config($this->config.$name));
    }

    public function mode(): string
    {
        $mode = (string) $this->setting('mode');

        return in_array($mode, ['review', 'auto'], true) ? $mode : 'off';
    }

    public function groupsByOrder(): bool
    {
        return (bool) config($this->config.'group_by_order');
    }

    /**
     * Invoices sharing this key go out in one email. Accounts payable works
     * one purchase order at a time, so a purchase never mixes two.
     */
    public function groupKey(OrderInvoice $invoice): string
    {
        if (! $this->groupsByOrder()) {
            return 'invoice-'.$invoice->id;
        }

        return 'order-'.$invoice->order_id
            .($this->forPurchases() ? '-po-'.self::purchaseOrderFor($invoice)?->id : '');
    }

    /** @param  Collection<int, OrderInvoice>  $invoices */
    public static function mixesPurchaseOrders(Collection $invoices): bool
    {
        return $invoices->contains(fn (OrderInvoice $invoice) => self::for($invoice)->forPurchases())
            && $invoices->map(fn (OrderInvoice $invoice) => self::purchaseOrderFor($invoice)?->id)->unique()->count() > 1;
    }

    public function reviewHours(): int
    {
        return max(0, (int) $this->setting('review_hours'));
    }

    public function channel(): string
    {
        if ($this->forPurchases()) {
            return (string) $this->setting('teams_channel');
        }

        return (string) (EmailTemplate::optionFor($this->key, 'teams_channel') ?: Preferences::get('leasing.okp_teams_channel'));
    }

    /** @return array<int, string> */
    public function recipients(): array
    {
        return EmailTemplate::recipientsFor($this->key, config($this->config.'to'));
    }

    /** @return array<int, string> the CC list as configured */
    public function configuredCc(): array
    {
        return EmailTemplate::ccFor($this->key, config($this->config.'cc'));
    }

    /** @return array<int, string> the CC list without anyone already in To */
    public function cc(): array
    {
        return array_values(array_diff($this->configuredCc(), $this->recipients()));
    }

    /** The lessor a lease invoice is for. A purchase has none. */
    public function lessor(): ?Supplier
    {
        return $this->forPurchases() ? null : OkayToPay::lessor();
    }

    /**
     * The addresses this email must not reach; any one stops the send. A
     * purchase stays inside the university. A lease may also reach its lessor.
     *
     * @param  array<int, string>  $addresses
     * @return array<int, string>
     */
    public function refused(array $addresses): array
    {
        $guard = app(LessorGuard::class);

        if ($this->forPurchases()) {
            return $guard->externalRecipients($addresses);
        }

        $lessor = $this->lessor();

        return $lessor ? $guard->foreignRecipients($lessor, $addresses) : $addresses;
    }

    /** @param  array<int, string>  $addresses */
    public function refusedReason(array $addresses): string
    {
        return trans('admin/purchase-orders/general.'.($this->forPurchases()
            ? 'okp_reason_external_recipient'
            : 'okp_reason_foreign_recipient'), ['addresses' => implode(', ', $addresses)]);
    }

    public function ineligibleReason(): string
    {
        return trans('admin/purchase-orders/general.'.($this->forPurchases()
            ? 'okp_reason_purchase_ineligible'
            : 'okp_reason_ineligible'));
    }
}
