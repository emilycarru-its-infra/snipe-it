<?php

namespace App\Services\Leasing;

use App\Models\EmailTemplate;
use App\Models\OkayToPayDelivery;
use App\Models\OkayToPayFlowRecord;
use App\Models\OkayToPayLegacySettlement;
use App\Models\Order;
use App\Models\OrderInvoice;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierAccount;
use App\Services\Settings\Preferences;
use App\Services\SupplierAccounts;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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

    /** @var array<string, mixed>|null what has been read so far, inside readingOnce() only */
    private static ?array $read = null;

    private function __construct(public readonly string $key, private readonly string $config) {}

    /**
     * Run one set of checks without reading the same settings and links for
     * each. Only for code that changes nothing. It is all forgotten at the
     * end, so the next set of checks reads everything afresh.
     *
     * @template T
     *
     * @param  Closure(): T  $checks
     * @return T
     */
    public static function readingOnce(Closure $checks): mixed
    {
        if (self::$read !== null) {
            return $checks();
        }

        self::$read = [];
        try {
            return $checks();
        } finally {
            self::$read = null;
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    private static function once(string $what, Closure $read): mixed
    {
        if (self::$read === null) {
            return $read();
        }
        if (! array_key_exists($what, self::$read)) {
            self::$read[$what] = $read();
        }

        return self::$read[$what];
    }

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

        return $invoice && self::isPurchase($order) && ! self::records($invoice)->contains('flow', self::LEASE)
            ? self::purchase()
            : self::lease();
    }

    /**
     * Who the order clearly says pays it, or null when it does not say.
     *
     * Only for deciding whether a handled invoice may be newly approved, so
     * each answer needs positive evidence: an active account of that kind and
     * payee, under its exact key, and a schedule that agrees. The OK to pay
     * funding lists are no evidence. They choose which invoices get an email,
     * not who pays them. for() is what decides the sending rules.
     */
    public static function payerOf(?Order $order): ?string
    {
        $account = SupplierAccounts::activeRecord($order?->funding_account);

        return match (true) {
            $order === null, $account === null => null,
            $account->kind === 'purchase' && $account->payee === 'ecu' && blank($order->lease_schedule) => self::PURCHASE,
            $account->kind === 'lease' && $account->payee === 'csi'
                && app(LessorGuard::class)->lessorForContract($order->lease_schedule) !== null => self::LEASE,
            default => null,
        };
    }

    /**
     * Why an invoice may not be newly approved, or null if this has nothing
     * against it. Once either flow has handled it, or its vendor and number,
     * every record must match who its order clearly says pays: the same flow
     * and, on a lease, the same known lessor. An unclear order or an unknown
     * lessor matches nothing. Does not depend on either flow's settings or
     * the invoice's own status.
     */
    public static function approvalConflict(OrderInvoice $invoice): ?string
    {
        $records = self::linkedRecords($invoice);
        if ($records->isEmpty()) {
            return null;
        }

        $flow = self::payerOf($invoice->order);
        $lessorId = $flow === self::LEASE ? self::lessorIdOn($invoice->order) : 0;
        if ($records->every(fn (OkayToPayFlowRecord $record) => $record->flow === $flow
            && $record->lessor_id === $lessorId && ($flow === self::PURCHASE || $lessorId !== 0))) {
            return null;
        }

        $unknown = $flow === null || $records->contains(fn (OkayToPayFlowRecord $record) => $record->flow === self::LEASE && $record->lessor_id === 0);

        return trans('admin/purchase-orders/general.'.($unknown && $records->unique('flow')->count() === 1
            ? 'okp_reason_payer_unclear'
            : 'okp_reason_other_flow'));
    }

    /**
     * Keep which flow handled this invoice, and for a lease the lessor on its
     * order's schedule, under its present identity. Never added beside a
     * record it disagrees with, and an unknown lessor never beside any.
     */
    public function remember(OrderInvoice $invoice): void
    {
        // Looked up first, so the lock comes before the transaction's first
        // ordinary read. See OkayToPayAcceptance::lockFacts().
        $supplierId = $invoice->order?->supplier_id;

        DB::transaction(function () use ($invoice, $supplierId) {
            Supplier::whereKey($supplierId)->lockForUpdate()->first();
            $lessorId = $this->lessorIdFor($invoice);

            if ($this->conflictsWith($invoice)
                || (! $this->forPurchases() && $lessorId === 0 && self::records($invoice)->isNotEmpty())) {
                return;
            }

            self::add($invoice->getKey(), self::identityOf($invoice)[1], $this->key, $lessorId);
        });
    }

    /** Adds a record unless that exact one exists. Never changes another. */
    public static function add(int $invoiceId, ?string $key, string $flow, int $lessorId): void
    {
        OkayToPayFlowRecord::query()->insertOrIgnore([
            'invoice_id' => $invoiceId,
            'invoice_key' => (string) $key,
            'flow' => $flow,
            'lessor_id' => $lessorId,
            'created_at' => now(),
        ]);
    }

    /** Copy an invoice's records to the vendor and number it has now. */
    public static function follow(OrderInvoice $invoice): void
    {
        $key = self::identityOf($invoice)[1];
        if ($key === null) {
            return;
        }

        foreach (OkayToPayFlowRecord::where('invoice_id', $invoice->getKey())->get() as $record) {
            self::add($record->invoice_id, $key, $record->flow, $record->lessor_id);
        }
    }

    /** The lessor whose lease this order's schedule is on, or 0 if not known. */
    public static function lessorIdOn(?Order $order): int
    {
        return (int) app(LessorGuard::class)->lessorForContract($order?->lease_schedule)?->id;
    }

    /** Who pays within this flow: the schedule's lessor, or 0 for a purchase. */
    public function lessorIdFor(OrderInvoice $invoice): int
    {
        return $this->forPurchases() ? 0 : self::lessorIdOn($invoice->order);
    }

    /**
     * Whether this invoice, or any with the same vendor and number, has been
     * handled for another payer: the other flow, another lessor, or a lessor
     * nobody can name. The other flow counts under any vendor and number it
     * has had. Permanent, because one payer may already have been told. With
     * no lessor on the order's own schedule there is none to
     * compare, and the lease checks hold it for that instead.
     */
    public function conflictsWith(OrderInvoice $invoice): bool
    {
        $lessorId = $this->lessorIdFor($invoice);

        return self::linkedRecords($invoice)->contains('flow', '!=', $this->key)
            || ($lessorId !== 0 && self::records($invoice)->contains('lessor_id', '!=', $lessorId));
    }

    /**
     * Every record for this invoice or its vendor and number, including those
     * of invoices that only took that vendor or number after being handled.
     *
     * @return Collection<int, OkayToPayFlowRecord>
     */
    public static function records(OrderInvoice $invoice): Collection
    {
        return self::once("records:{$invoice->getKey()}:{$invoice->order_id}:{$invoice->invoice_number}", fn () => self::findRecords($invoice));
    }

    /** @return Collection<int, OkayToPayFlowRecord> */
    private static function findRecords(OrderInvoice $invoice): Collection
    {
        [$ids, $key] = self::identityOf($invoice);

        return OkayToPayFlowRecord::query()
            ->whereIn('invoice_id', $ids)
            ->when($key !== null, fn ($query) => $query->orWhere('invoice_key', $key))
            ->get();
    }

    /** Keep a vendor and number an invoice has had, even if nothing handled it. */
    public static function keepIdentity(int $invoiceId, ?string $key): void
    {
        if ($key !== null) {
            DB::table('okay_to_pay_identities')->insertOrIgnore([
                'invoice_id' => $invoiceId, 'invoice_key' => $key, 'created_at' => now(),
            ]);
        }
    }

    /**
     * Every row, and every vendor and number, that leads back to this invoice
     * through any number of edits. A row leads to each identity it has had,
     * and an identity to each row that has had it. Either may be long gone.
     *
     * @return array{array<int, int>, array<int, string>} row ids, then keys
     */
    private static function linked(OrderInvoice $invoice): array
    {
        return self::once("linked:{$invoice->getKey()}:{$invoice->order_id}:{$invoice->invoice_number}", fn () => self::findLinked($invoice));
    }

    /** @return array{array<int, int>, array<int, string>} */
    private static function findLinked(OrderInvoice $invoice): array
    {
        [$ids, $key] = self::identityOf($invoice);
        $keys = array_filter([$key]);

        do {
            $found = count($ids) + count($keys);
            foreach (['okay_to_pay_identities', 'okay_to_pay_flows', 'okay_to_pay_deliveries', 'okay_to_pay_legacy_settlements'] as $table) {
                $rows = DB::table($table)->whereIn('invoice_id', $ids)->orWhereIn('invoice_key', $keys)->get(['invoice_id', 'invoice_key']);
                $ids = array_values(array_unique([...$ids, ...$rows->pluck('invoice_id')->map(fn ($id) => (int) $id)->all()]));
                $keys = array_values(array_unique([...$keys, ...$rows->pluck('invoice_key')->filter()->all()]));
            }
        } while (count($ids) + count($keys) > $found);

        return [$ids, $keys];
    }

    /** @return Collection<int, OkayToPayFlowRecord> */
    private static function linkedRecords(OrderInvoice $invoice): Collection
    {
        [$ids, $keys] = self::linked($invoice);

        return OkayToPayFlowRecord::whereIn('invoice_id', $ids)->orWhereIn('invoice_key', $keys)->get();
    }

    /**
     * Every claim for this invoice under any identity that leads back to it.
     * The one check for approval, acceptance, claiming and handing off a
     * purchase.
     *
     * @return Collection<int, OkayToPayDelivery>
     */
    public static function claims(OrderInvoice $invoice): Collection
    {
        [$ids, $keys] = self::linked($invoice);

        return OkayToPayDelivery::whereIn('invoice_id', $ids)->orWhereIn('invoice_key', $keys)->get();
    }

    /** The same for an earlier approval or send that left only a settlement. */
    public static function settledUnderAnyIdentity(OrderInvoice $invoice): bool
    {
        [$ids, $keys] = self::linked($invoice);

        return OkayToPayLegacySettlement::whereIn('invoice_id', $ids)->orWhereIn('invoice_key', $keys)->exists();
    }

    /**
     * The invoices that have this one's vendor and number now, itself
     * included, and the key both are stored under (null if either is missing).
     *
     * @return array{array<int, int>, ?string}
     */
    public static function identityOf(OrderInvoice $invoice): array
    {
        return self::once("identity:{$invoice->getKey()}:{$invoice->order_id}:{$invoice->invoice_number}", fn () => self::findIdentity($invoice));
    }

    /** @return array{array<int, int>, ?string} */
    private static function findIdentity(OrderInvoice $invoice): array
    {
        $supplierId = Order::withTrashed()->whereKey($invoice->order_id)->value('supplier_id');
        $key = OkayToPayHistory::identityKey($supplierId, $invoice->invoice_number);

        $ids = $key === null ? collect() : DB::table('order_invoices')
            ->join('orders', 'orders.id', '=', 'order_invoices.order_id')
            ->where('orders.supplier_id', $supplierId)
            ->whereRaw('LOWER(TRIM(order_invoices.invoice_number)) = ?', [mb_strtolower(trim($invoice->invoice_number))])
            ->pluck('order_invoices.id');

        return [$ids->push($invoice->getKey() ?? 0)->map(fn ($id) => (int) $id)->unique()->values()->all(), $key];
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

    /**
     * Whether an order has signs of being a purchase that something else
     * contradicts: a purchase account, by its own kind or by being listed as
     * one, that is on a schedule, is also listed as a lease account, or is
     * listed but retired, missing or not really a purchase account.
     *
     * A clear lease is not one, and neither is an order with no such sign,
     * such as one with no account. This is only for approvals. for() still
     * decides how an invoice is sent.
     */
    public static function isUnclearPurchase(?Order $order): bool
    {
        $stored = (string) $order?->funding_account;
        if ($stored === '' || self::isPurchase($order) || self::payerOf($order) === self::LEASE) {
            return false;
        }

        // An old name still says which account was meant, retired or not.
        $key = SupplierAccounts::LEGACY_ALIASES[$stored] ?? $stored;
        $listed = in_array($key, Preferences::get('leasing.purchase_okp_funding_accounts'), true);
        $kind = SupplierAccount::where('key', $key)->value('kind');

        return ($listed || $kind === 'purchase')
            && (filled($order->lease_schedule)
                || in_array($key, Preferences::get('leasing.okp_funding_accounts'), true)
                || ($listed && self::payerOf($order) !== self::PURCHASE));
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
        return self::once("setting:$this->key:$name", fn () => EmailTemplate::optionFor($this->key, $name, config($this->config.$name)));
    }

    /**
     * "off", "review" or "auto". A purchase mode that is none of these is
     * "invalid", which holds purchases: reading it as off would turn their
     * checks off too.
     */
    public function mode(): string
    {
        $mode = (string) $this->setting('mode');

        return match (true) {
            in_array($mode, ['review', 'auto'], true) => $mode,
            $this->forPurchases() && ! in_array($mode, ['', 'off'], true) => 'invalid',
            default => 'off',
        };
    }

    /** Whether a cutoff is set at all, readable or not. */
    public function hasCutoff(): bool
    {
        return trim((string) $this->setting('invoices_from')) !== '';
    }

    /** The first day covered, or null if none is set or it is not a real date. */
    public function cutoff(): ?Carbon
    {
        $from = (string) $this->setting('invoices_from');

        return preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $from, $part) && checkdate((int) $part[2], (int) $part[3], (int) $part[1])
            ? Carbon::parse($from)->startOfDay()
            : null;
    }

    /**
     * The settings that are set to something they cannot mean.
     *
     * @return array<int, string>
     */
    public function invalidSettings(): array
    {
        $from = (string) $this->setting('from_address');

        return array_keys(array_filter([
            'mode' => $this->mode() === 'invalid',
            'invoices_from' => $this->hasCutoff() && $this->cutoff() === null,
            'review_hours' => ! preg_match('/^\d{1,4}\z/', (string) $this->setting('review_hours')),
            'acceptance_mode' => ! in_array($this->setting('acceptance_mode'), ['explicit', 'inventory'], true),
            'from_address' => $from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL) === false,
        ]));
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
