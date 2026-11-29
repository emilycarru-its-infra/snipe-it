<?php

namespace App\Services\Leasing;

use App\Models\OrderInvoice;

/**
 * What accounts payable's own record of an invoice means for its OK to pay.
 * It can only ever stop a send or an approval, never allow one: the person
 * who records a payment can also be the one who approves.
 *
 * This is the only place that decides. If accounts payable normally enters an
 * invoice before our OK, this is what changes: let that evidence be Clear.
 */
enum AccountsPayableState
{
    /** Nothing recorded, so the other checks decide. */
    case Clear;

    /** Something is recorded that says nothing about payment. Held for a person. */
    case Unsettled;

    /**
     * Any sign it is paid, about to be, or voided, even one that something
     * else contradicts. Their record stands, and there is nothing to approve.
     */
    case Settled;

    public static function of(OrderInvoice $invoice): self
    {
        return match (true) {
            in_array($invoice->ap_status, ['scheduled', 'paid', 'partially_paid', 'voided'], true),
            $invoice->ap_paid_at !== null,
            (float) $invoice->ap_paid_amount > 0 => self::Settled,
            // Entered, on hold, a status we do not know, or only a voucher,
            // payment method or reference.
            $invoice->hasPaymentRecord(),
            filled($invoice->ap_payment_method),
            filled($invoice->ap_payment_reference) => self::Unsettled,
            default => self::Clear,
        };
    }

    /** Why this stops a send or a new approval, or null if it does not. */
    public function reason(): ?string
    {
        return match ($this) {
            self::Clear => null,
            self::Unsettled => trans('admin/purchase-orders/general.okp_reason_ap_unsettled'),
            self::Settled => trans('admin/purchase-orders/general.okp_reason_ap_settled'),
        };
    }
}
