<?php

namespace App\Services\Leasing;

use App\Models\OrderInvoice;

/**
 * What accounts payable's own record of an invoice means for its OK to pay.
 *
 * This is the only place that decides. If accounts payable normally enters an
 * invoice before our OK, this is what changes: let that evidence be Clear.
 */
enum AccountsPayableState
{
    /** Nothing recorded, so it can go ahead. */
    case Clear;

    /** Something is recorded that does not prove payment. Held for a person. */
    case Unsettled;

    /**
     * Scheduled, voided, or signs of payment that something else contradicts.
     * Never sent, and not approved until a person has reconciled it.
     */
    case Stopped;

    /** Proven paid, and nothing contradicts it. Never sent. */
    case Paid;

    public static function of(OrderInvoice $invoice): self
    {
        $status = (string) $invoice->ap_status;
        $amount = $invoice->ap_paid_amount;
        $statusSaysPaid = in_array($status, ['paid', 'partially_paid'], true);

        if ($statusSaysPaid || $invoice->ap_paid_at !== null || (float) $amount > 0) {
            $agrees = ($statusSaysPaid || $status === '')
                && ($amount === null || (float) $amount > 0)
                && ! $invoice->ap_paid_at?->isFuture();

            return $agrees ? self::Paid : self::Stopped;
        }

        return match (true) {
            in_array($status, ['scheduled', 'voided'], true) => self::Stopped,
            // Entered, on hold, a status we do not know, or only a voucher,
            // payment method or reference.
            $invoice->hasPaymentRecord(),
            filled($invoice->ap_payment_method),
            filled($invoice->ap_payment_reference) => self::Unsettled,
            default => self::Clear,
        };
    }

    /** Whether an OK to pay could still be needed, if every check passes. */
    public function canStillSend(): bool
    {
        return $this === self::Clear || $this === self::Unsettled;
    }

    /** Why this stops a send or a new approval, or null if it does not. */
    public function reason(): ?string
    {
        return match ($this) {
            self::Clear => null,
            self::Unsettled => trans('admin/purchase-orders/general.okp_reason_ap_unsettled'),
            self::Stopped => trans('admin/purchase-orders/general.okp_reason_ap_stopped'),
            self::Paid => trans('admin/purchase-orders/general.okp_reason_ap_paid'),
        };
    }
}
