{{-- Which account an order is charged to, and for a lease which CSI
     schedule it rides.

     Rendered into whichever form is asking — the decision form when the
     order is still pending, its own form once it is approved — so the
     account is set at the natural moment rather than on a separate screen.
     The schedule list leads with the pair open for ordering, derived from
     the quarterly cadence rather than the CSI mirror — the schedule being
     ordered against commences next quarter and CSI has not published it
     yet, so the mirror never holds the right answer. --}}
<div class="form-group" style="margin-bottom:8px;">
    <label for="{{ $formId }}-account" class="text-muted" style="font-weight:400; font-size:12px;">
        {{ trans('admin/store/general.funding_label') }}
    </label>
    <select name="funding_account" id="{{ $formId }}-account" class="form-control input-sm"
            form="{{ $formId }}" data-lease-toggle="{{ $formId }}-schedule">
        <option value="">{{ trans('admin/store/general.funding_unset') }}</option>
        @foreach ($fundingAccounts as $account)
            <option value="{{ $account }}" @selected($order->funding_account === $account)>
                {{ \App\Services\SupplierAccounts::label($account) }}
            </option>
        @endforeach
    </select>
</div>

<div class="form-group" id="{{ $formId }}-schedule" style="margin-bottom:8px;"
     @unless (\App\Services\SupplierAccounts::needsSchedule($order->funding_account)) hidden @endunless>
    <label for="{{ $formId }}-schedule-input" class="text-muted" style="font-weight:400; font-size:12px;">
        {{ trans('admin/store/general.funding_schedule_label') }}
    </label>
    @if (empty($leaseSchedules))
        <select name="lease_schedule" id="{{ $formId }}-schedule-input" form="{{ $formId }}" class="form-control input-sm" disabled>
            <option value="">{{ trans('admin/store/general.funding_schedule_none') }}</option>
        </select>
        <span class="help-block" style="margin:2px 0 0; font-size:11px;">{{ trans('admin/store/general.funding_schedule_none') }}</span>
    @else
        <select name="lease_schedule" id="{{ $formId }}-schedule-input" form="{{ $formId }}" class="form-control input-sm">
            @foreach ($leaseSchedules as $schedule)
                <option value="{{ $schedule }}" @selected($order->lease_schedule === $schedule)>{{ \App\Models\CsiSchedule::scheduleLabel($schedule) }}</option>
            @endforeach
        </select>
    @endif
</div>

{{-- The purchase order CDW quotes back on the invoice. An order is held
     until it has one; a lease may take the one its schedule already uses. --}}
@php($openPurchaseOrders = \App\Models\PurchaseOrder::openForStore())
@php($schedulePurchaseOrder = $order->purchase_order_id === null ? $order->purchaseOrderForSend() : null)
<div class="form-group" style="margin-bottom:8px;">
    <label for="{{ $formId }}-po" class="text-muted" style="font-weight:400; font-size:12px;">
        {{ trans('admin/store/general.funding_purchase_order_label') }}
    </label>
    <select name="purchase_order_id" id="{{ $formId }}-po" form="{{ $formId }}" class="form-control input-sm">
        <option value="">{{ $schedulePurchaseOrder ? $schedulePurchaseOrder->po_number.' · '.trans('admin/store/general.funding_schedule_label') : trans('admin/store/general.funding_purchase_order_unset') }}</option>
        @foreach ($openPurchaseOrders as $purchaseOrder)
            <option value="{{ $purchaseOrder->id }}" @selected($order->purchase_order_id === $purchaseOrder->id)>{{ $purchaseOrder->po_number }}</option>
        @endforeach
    </select>
</div>

{{-- The GL the order is charged to. The requester may have given one; a
     value here replaces it, and a blank keeps it. --}}
<div class="form-group" style="margin-bottom:8px;">
    <label for="{{ $formId }}-gl" class="text-muted" style="font-weight:400; font-size:12px;">
        {{ trans('admin/store/general.funding_gl_label') }}
    </label>
    <input type="text" name="gl_code" id="{{ $formId }}-gl" form="{{ $formId }}" maxlength="64"
           class="form-control input-sm" value="{{ $order->gl_code }}">
</div>
