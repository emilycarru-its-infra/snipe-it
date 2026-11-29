<?php

namespace App\Services\Leasing;

use App\Models\Actionlog;
use App\Models\OkayToPayAcceptance;
use App\Models\OkayToPayDelivery;
use App\Models\OkayToPayFlowRecord;
use App\Models\OkayToPayLegacySettlement;
use App\Models\OrderInvoice;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Works out who was told about invoices handled by a build that did not
 * record it. The migration runs it over everything; afterwards it runs for
 * one invoice at a time, for work the old build did during a deploy.
 *
 * A lessor is only named on proof. For a claim, that is what was frozen with
 * it. For an invoice nobody has been told about or approved, it is the
 * order's schedule. Anything else stays unknown, which blocks new approvals.
 * Today's settings are never proof, and a known payer is never changed.
 */
class OkayToPayFlowEvidence
{
    /**
     * The one settlement that means nobody was told: an ordinary approval.
     * Any other, even one not known here, means a lessor may have been.
     */
    private const NOT_TOLD = 'legacy_approved';

    public function __construct(private readonly LessorGuard $guard) {}

    /** Everything at once, before any build that records flows has run. */
    public function backfill(): void
    {
        OkayToPayDelivery::whereNull('flow')->eachById(fn (OkayToPayDelivery $claim) => $this->settleClaim($claim));
        OkayToPayLegacySettlement::where('reason', '!=', self::NOT_TOLD)
            ->eachById(fn (OkayToPayLegacySettlement $settlement) => $this->coverSettlement($settlement));
        self::handledRows()->eachById(fn (OrderInvoice $invoice) => $this->coverRow($invoice));
    }

    /** The same, for one invoice and every other with its vendor and number. */
    public function reconcile(OrderInvoice $invoice): void
    {
        [$ids, $key] = OkayToPayFlow::identityOf($invoice);
        $same = fn ($query) => $query->whereIn('invoice_id', $ids)
            ->when($key !== null, fn ($query) => $query->orWhere('invoice_key', $key));

        OkayToPayDelivery::whereNull('flow')->where($same)->get()->each(fn ($claim) => $this->settleClaim($claim));
        OkayToPayLegacySettlement::where('reason', '!=', self::NOT_TOLD)->where($same)->get()
            ->each(fn ($settlement) => $this->coverSettlement($settlement));

        // A row can be held with no record because it conflicted with one, so
        // only when there is none at all was it the old build that handled it.
        if (OkayToPayFlow::records($invoice)->isEmpty()) {
            self::handledRows()->whereIn('id', $ids)->get()->each(fn ($row) => $this->coverRow($row));
        }

        OkayToPayFlow::records($invoice)
            ->filter(fn ($record) => $record->flow === OkayToPayFlow::LEASE && $record->lessor_id === 0)
            ->pluck('invoice_id')->unique()
            ->each(fn ($id) => $this->completeUnsent((int) $id));
    }

    /**
     * Saved data nobody can make sense of proves nothing, so it is unknown and
     * the rest carry on. A database error is not that, and is not hidden.
     *
     * @template T
     *
     * @param  Closure(): T  $proof
     * @param  T  $unknown
     * @return T
     */
    private function orUnknown(string $what, Closure $proof, mixed $unknown): mixed
    {
        try {
            return $proof();
        } catch (\PDOException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error("OK to pay: could not tell who $what was for, so it is unknown: ".$e->getMessage(), ['exception' => $e]);

            return $unknown;
        }
    }

    /** @return Builder<OrderInvoice> */
    private static function handledRows(): Builder
    {
        return OrderInvoice::query()->where(fn ($query) => $query
            ->where(fn ($status) => $status->whereNotNull('okp_status')->where('okp_status', '!=', ''))
            ->orWhereNotNull('okp_sent_at'));
    }

    /** Judged once, so a later change to a lessor or prefix cannot alter it. */
    private function settleClaim(OkayToPayDelivery $claim): void
    {
        [$flow, $lessorId] = $this->orUnknown("claim {$claim->id}", fn () => $this->payerOfClaim($claim), [OkayToPayFlow::LEASE, 0]);

        DB::transaction(function () use ($claim, $flow, $lessorId) {
            $judged = DB::table('okay_to_pay_deliveries')->where('id', $claim->id)->whereNull('flow')
                ->update(['flow' => $flow, 'lessor_id' => $lessorId]);

            if ($judged) {
                OkayToPayFlow::add($claim->invoice_id, $claim->invoice_key, $flow, $lessorId);
            }
        });
    }

    private function coverSettlement(OkayToPayLegacySettlement $settlement): void
    {
        if (! OkayToPayFlowRecord::where('invoice_id', $settlement->invoice_id)->exists()) {
            OkayToPayFlow::add($settlement->invoice_id, $settlement->invoice_key, OkayToPayFlow::LEASE, 0);
        }
    }

    private function coverRow(OrderInvoice $invoice): void
    {
        if (! OkayToPayFlowRecord::where('invoice_id', $invoice->id)->exists()) {
            OkayToPayFlow::add($invoice->id, OkayToPayFlow::identityOf($invoice)[1], OkayToPayFlow::LEASE,
                $this->orUnknown("invoice {$invoice->id}", fn () => $this->lessorIfUnsent($invoice), 0));
        }
    }

    /** Fills in an unknown lessor, once, while nobody can have been told. */
    private function completeUnsent(int $invoiceId): void
    {
        $invoice = OrderInvoice::find($invoiceId);
        if (! $invoice || OkayToPayFlowRecord::where('invoice_id', $invoiceId)
            ->where(fn ($query) => $query->where('lessor_id', '!=', 0)->orWhere('flow', '!=', OkayToPayFlow::LEASE))->exists()) {
            return;
        }

        if ($lessorId = $this->lessorIfUnsent($invoice)) {
            DB::table('okay_to_pay_flows')->where('invoice_id', $invoiceId)
                ->where('flow', OkayToPayFlow::LEASE)->where('lessor_id', 0)
                ->update(['lessor_id' => $lessorId]);
        }
    }

    /**
     * The lessor on the order's schedule, if this invoice, and any other with
     * its vendor and number, was never claimed, sent, settled or approved.
     */
    private function lessorIfUnsent(OrderInvoice $invoice): int
    {
        [$ids, $key] = OkayToPayFlow::identityOf($invoice);

        $unsent = in_array($invoice->okp_status, [OkayToPay::QUEUED, OkayToPay::HELD], true)
            && ! $invoice->okp_sent_at
            && ! $invoice->isApproved()
            && ! $invoice->approved_at
            && ! OkayToPayDelivery::whereIn('invoice_id', $ids)
                ->when($key !== null, fn ($query) => $query->orWhere('invoice_key', $key))->exists()
            && ! OkayToPayHistory::blocked($invoice)
            // Reopening clears the signature but not the history.
            && ! Actionlog::where('item_type', OrderInvoice::class)->where('item_id', $invoice->id)
                ->where('log_meta', 'like', '%"approval_status":{%"new":"approved"}%')->exists();

        return $unsent ? OkayToPayFlow::lessorIdOn($invoice->order) : 0;
    }

    /** @return array{string, int} */
    private function payerOfClaim(OkayToPayDelivery $claim): array
    {
        $acceptance = OkayToPayAcceptance::find($claim->acceptance_id);
        if (! $acceptance || (int) $acceptance->invoice_id !== (int) $claim->invoice_id
            || $acceptance->decision !== 'accept' || $acceptance->fingerprint !== $claim->fingerprint) {
            return [OkayToPayFlow::LEASE, 0];
        }

        $snapshot = (array) $acceptance->snapshot;
        if (($snapshot['flow'] ?? null) === OkayToPayFlow::PURCHASE) {
            return [OkayToPayFlow::PURCHASE, 0];
        }

        // Positions as OkayToPayAcceptance::snapshot() has always saved them.
        $lessor = $this->guard->lessorForContract($snapshot['order'][6] ?? null);
        if (! $lessor) {
            return [OkayToPayFlow::LEASE, 0];
        }

        foreach ($snapshot['lines'] ?? [] as $line) {
            if (! empty($line[13]) && (int) $line[13] !== (int) $lessor->id) {
                return [OkayToPayFlow::LEASE, 0];
            }
        }

        // The schedule says whose lease it was; the addresses, who was told.
        $to = array_filter(array_map('trim', explode(',', (string) $claim->recipients)));
        $cc = array_filter(array_map('trim', explode(',', (string) $claim->cc)));
        $told = array_filter($to, fn ($address) => in_array(
            strtolower(substr(strrchr($address, '@') ?: '', 1)), $this->guard->domains($lessor), true));

        return [OkayToPayFlow::LEASE, $told && ! $this->guard->foreignRecipients($lessor, array_merge($to, $cc)) ? (int) $lessor->id : 0];
    }
}
