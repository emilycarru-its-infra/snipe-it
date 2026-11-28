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

    /** Paid, about to be, or voided. There is nothing left to authorize. */
    case Settled;

    public static function of(OrderInvoice $invoice): self
    {
        return match (true) {
            in_array($invoice->ap_status, ['scheduled', 'paid', 'partially_paid', 'voided'], true),
            $invoice->ap_paid_at !== null,
            (float) $invoice->ap_paid_amount > 0,
            filled($invoice->ap_payment_method),
            filled($invoice->ap_payment_reference) => self::Settled,
            // Entered, on hold, a status we do not know, or only a voucher.
            $invoice->hasPaymentRecord() => self::Unsettled,
            default => self::Clear,
        };
    }
}
