<?php

namespace App\Services\Leasing;

use App\Models\OrderInvoice;

/**
 * What accounts payable's own record of an invoice means for its OK to pay.
 * It can only ever stop a send or an approval, never allow one: the person
 * who records a payment can also be the one who approves.
 *
 * This is the only place that decides. Accounts payable can enter an invoice
 * before or after our OK. The order does not matter, so doing that is Clear.
 */
enum AccountsPayableState
{
    /**
     * Nothing recorded, or only that it was entered, is on hold or has a
     * voucher number. The other checks decide, and this replaces none of them.
     */
    case Clear;

    /** Something that could be about payment but does not prove it. Held for a person. */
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
            // A status we do not know, a zero or negative amount, or a payment
            // method or reference, whatever else is recorded.
            ! in_array((string) $invoice->ap_status, ['', 'entered', 'on_hold'], true),
            $invoice->ap_paid_amount !== null,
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
