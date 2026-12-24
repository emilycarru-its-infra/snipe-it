<?php

namespace App\Http\Transformers;

use App\Models\UserAgreement;

/** Stored ledger observations, never a new signature, repayment decision or verified file. */
class AgreementObservationsTransformer
{
    public const FIELDS = [
        'id', 'agreement_type', 'lifecycle_stage', 'user_id', 'asset_id', 'stated_intent', 'intent_reconciled_at',
        'base_program_price', 'device_cost', 'top_up_amount', 'buyout_cost', 'payment_method',
        'installment_count', 'installment_amount', 'balance_paid', 'balance_remaining',
        'terms_accepted_at', 'signed_at', 'pickup_instructions_sent_at', 'pickup_instructions_sending_at', 'sent_to_payroll_at', 'deployed_at', 'closed_at',
        'cancelled_at', 'created_at', 'updated_at', 'notes', 'reminders_sent', 'last_reminder_sent_at',
        'cancelled_by_id', 'cancellation_reason', 'sent_to_payroll_by_id',
    ];

    public function transform(UserAgreement $row): array
    {
        $facts = [];
        foreach (self::FIELDS as $field) {
            // Preserve stored decimals and literal timestamps without display formatting,
            // recalculating balances or asserting the timezone of historical timestamps.
            $value = $row->getRawOriginal($field);
            $facts[$field] = $value === null ? null : (string) $value;
        }
        $facts['is_application'] = $row->isApplication();
        $facts['reminders_sent'] = (int) $row->reminders_sent;
        // A request still waiting for its signature: when it went out, and the words the person
        // was sent. Those were captured then, so later settings must not stand in for them.
        $request = $row->checkoutAcceptance;
        $waiting = $request !== null && $request->isPending();
        $facts['signature_requested_at'] = $waiting ? $request->getRawOriginal('created_at') : null;
        $sent = $waiting ? (string) $request->eula_text_override : '';
        $facts['requested_terms_title'] = $sent === '' ? null : UserAgreement::eulaTitle($row->agreement_type);
        $facts['requested_terms_body'] = $sent === '' ? null : $sent;
        $facts['installment_count'] = $row->installment_count === null ? null : (int) $row->installment_count;
        foreach (['pdf', 'signed_pdf'] as $kind) {
            $path = $row->getRawOriginal($kind.'_path');
            $facts[$kind.'_reference_present'] = $path !== null && $path !== '';
        }

        return $facts;
    }
}
