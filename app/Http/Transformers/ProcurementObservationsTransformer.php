<?php

namespace App\Http\Transformers;

use Illuminate\Database\Eloquent\Model;

/** Stored facts and child coverage counts. A person is only a user id; the emails copied on an
 * order (order_cc) are never served. */
class ProcurementObservationsTransformer
{
    public const FIELDS = [
        'purchase-orders' => ['id', 'po_number', 'title', 'supplier_id', 'fiscal_year', 'budget',
            'cost_center', 'status', 'order_date', 'company_id', 'notes', 'created_by'],
        'orders' => ['id', 'order_number', 'purchase_order_id', 'supplier_id', 'status', 'is_planned',
            'fiscal_year', 'order_date', 'expected_date', 'received_date', 'order_cost',
            'funding_account', 'lease_schedule', 'quote_number', 'quote_total', 'quote_expires_at',
            'quote_confirmed_at', 'vendor_sent_at', 'vendor_order_number', 'vendor_changes_at',
            'vendor_changes_notes', 'internal_order_number', 'eta_requested_at', 'eta_request_count',
            'company_id', 'notes', 'created_by', 'observed_line_count', 'observed_invoice_count', 'observed_shipment_count'],
        'order-lines' => ['id', 'order_id', 'purchase_order_id', 'invoice_id', 'shipment_id', 'catalog_item_id',
            'item_type', 'item_id', 'description', 'vendor_sku', 'mfr_part_number', 'quantity',
            'quoted_quantity', 'replaces_asset_id', 'unit_of_measure', 'unit_cost', 'warranty_cost',
            'received_at'],
        'order-shipments' => ['id', 'order_id', 'tracking_number', 'tracking_carrier', 'shipped_date', 'received_date', 'notes'],
        'order-invoices' => ['id', 'order_id', 'purchase_order_id', 'invoice_number', 'invoice_date',
            'subtotal', 'tax_gst', 'tax_pst', 'shipping', 'total', 'invoice_type', 'approval_status',
            'approved_at', 'approved_by', 'notes', 'is_final_invoice', 'usage_tag', 'contract_reference', 'attestation_type',
            'ap_voucher_number', 'ap_status', 'ap_paid_at', 'ap_paid_amount', 'ap_payment_method',
            'ap_payment_reference', 'ap_synced_at'],
    ];

    public function transform(Model $row, string $family): array
    {
        $facts = [];
        foreach (self::FIELDS[$family] as $field) {
            $value = $row->getRawOriginal($field);
            $facts[$field] = $value === null ? null : (string) $value;
        }

        return $facts;
    }
}
