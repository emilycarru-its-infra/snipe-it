<?php

namespace App\Http\Controllers\Api;

use App\Helpers\Helper;
use App\Http\Controllers\Controller;
use App\Models\CsiSchedule;
use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Models\StoreApprover;
use App\Models\StoreOrder;
use App\Models\User;
use App\Services\StoreOrderDecision;
use App\Services\StoreOrderNotifier;
use App\Services\StoreOrderPlacement;
use App\Services\StoreOrderQuote;
use App\Services\StoreOrderRevision;
use App\Services\StoreOrderVendorOrder;
use App\Services\StoreVendorOrderDispatch;
use App\Services\SupplierAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The webhook-facing side of a store order's lifecycle: when
 * cdw-orders-listener receives the vendor's shipment event, it lands the
 * tracking number, serials and status here, which updates what the
 * requester sees and sends them the shipped/arrived email.
 */
class StoreOrdersController extends Controller
{
    /**
     * The approval queue, readable without a browser session. The web queue
     * renders the same set; this is the shape a script or an agent needs to
     * answer "what is waiting on a decision, and for how much" without
     * driving the page.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('view', Requisition::class);

        $validated = $request->validate([
            'status' => 'nullable|string|in:'.implode(',', StoreOrder::STATUSES),
            'limit' => 'nullable|integer|min:1|max:500',
            'offset' => 'nullable|integer|min:0',
        ]);

        $query = StoreOrder::with(['user', 'items', 'purchaseOrder'])
            ->when($validated['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderBy('created_at');

        $total = $query->count();
        $orders = $query->skip($validated['offset'] ?? 0)
            ->take($validated['limit'] ?? 100)
            ->get();

        return response()->json([
            'total' => $total,
            'rows' => $orders->map(fn (StoreOrder $order) => $this->row($order))->all(),
        ]);
    }

    /**
     * Place an order as the caller. Procurement staff may select a requester. Same service as the form, so the order lands in the queue
     * with its placeholder assets and the requester's email exactly as if
     * it had been clicked through.
     */
    public function store(Request $request, StoreOrderPlacement $placement): JsonResponse
    {
        if (! $request->user()?->canUseStore()) {
            return response()->json(
                Helper::formatStandardApiResponse('error', null, trans('general.insufficient_permissions')),
                403
            );
        }

        $selection = $request->validate([
            'requester_id' => 'nullable|integer|exists:users,id,deleted_at,NULL,activated,1',
        ]);

        $requester = $request->user();
        if (isset($selection['requester_id']) && (int) $selection['requester_id'] !== (int) $requester->id) {
            $this->authorize('create', Requisition::class);
            $requester = User::findOrFail($selection['requester_id']);
            abort_unless($requester->canUseStore(), 403);
        }

        $validated = $request->validate(StoreOrderPlacement::rules($request, $requester));
        $result = $placement->place($requester, $validated);

        if ($result['error'] !== null) {
            return response()->json(
                Helper::formatStandardApiResponse('error', null, trans('admin/store/general.'.$result['error'])),
                422
            );
        }

        Log::info('Store order placed through API', [
            'order_id' => $result['order']->id,
            'actor_id' => $request->user()->id,
            'requester_id' => $requester->id,
        ]);

        return response()->json(Helper::formatStandardApiResponse(
            'success',
            $this->row($result['order']->fresh(['user', 'items', 'purchaseOrder'])),
            trans('admin/store/general.order_placed')
        ));
    }

    public function revise(Request $request, StoreOrder $order, StoreOrderRevision $revision): JsonResponse
    {
        $this->authorize('update', Requisition::class);
        $data = $request->validate([
            'revision' => 'required|string|size:64',
            'reason' => 'required|string|max:2000',
            'notes' => 'nullable|string|max:65535',
            'decision_notes' => 'nullable|string|max:65535',
            'gl_code' => 'nullable|string|max:64',
            'items' => 'required|array|min:1|max:50',
            'items.*.catalog_item_id' => 'required|integer|distinct|exists:catalog_items,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_cost' => 'required|numeric|min:0',
            'items.*.replaces_catalog_item_id' => 'nullable|integer|distinct|exists:catalog_items,id',
        ]);
        $result = $revision->revise($order, $data);

        return response()->json(Helper::formatStandardApiResponse('success', [
            'order' => $this->row($result['order']),
            'released_asset_ids' => $result['released_asset_ids'],
        ], 'Request revised. No purchase confirmation or email was sent.'));
    }

    /**
     * Approve or decline one order — the same decision the queue's buttons
     * make, including releasing a declined order's provisioned assets and
     * telling the requester either way. Kept beside the web controller
     * deliberately: two doors onto one decision must not drift, so both
     * call the same service.
     */
    public function decide(Request $request, StoreOrder $order): JsonResponse
    {
        abort_unless(StoreApprover::allows(auth()->user()), 403);

        $validated = $request->validate([
            'decision' => 'required|string|in:approved,declined',
            'decision_notes' => 'nullable|string|max:65535',
            'funding_account' => 'nullable|string|in:'.implode(',', StoreOrder::fundingAccounts()),
            'lease_schedule' => 'nullable|string|max:32',
            'purchase_order_id' => 'nullable|integer|exists:purchase_orders,id',
            'gl_code' => 'nullable|string|max:64',
            'cc_requester' => 'nullable|boolean',
        ]);

        if ($order->status !== 'pending') {
            return response()->json(
                Helper::formatStandardApiResponse('error', null, trans('admin/store/general.queue_already_decided')),
                422
            );
        }

        $vendor = app(StoreOrderDecision::class)->decide($order, $validated);
        $outcome = StoreOrderDecision::outcome($validated['decision'], $vendor);

        return response()->json(Helper::formatStandardApiResponse(
            'success',
            $this->row($order->fresh(['user', 'items', 'purchaseOrder'])) + ['vendor_send' => $vendor],
            $outcome['message']
        ));
    }

    /**
     * Set (or correct) the account an approved order is charged to.
     *
     * Separate from decide() because the account is commonly settled after
     * approval — the schedule rolls over between the decision and the batch,
     * or the order was approved before anyone knew which budget it belonged
     * to. Without this the only door was the queue page, and setting an
     * account on sixteen orders meant sixteen clicks.
     */
    public function funding(Request $request, StoreOrder $order): JsonResponse
    {
        $this->authorize('update', Requisition::class);

        $validated = $request->validate([
            'funding_account' => 'nullable|string|in:'.implode(',', StoreOrder::fundingAccounts()),
            'lease_schedule' => 'nullable|string|max:32',
            'purchase_order_id' => 'nullable|integer|exists:purchase_orders,id',
            'gl_code' => 'nullable|string|max:64',
            'cc_requester' => 'nullable|boolean',
        ]);

        $account = $validated['funding_account'] ?? null;

        // The account already says which of the open pair an order belongs
        // on — admin rides the four-year return, curriculum the five-year
        // own — so the caller does not have to name it. An explicit value
        // still wins, for a correction onto an earlier schedule.
        $schedule = $validated['lease_schedule'] ?? null;

        if ($schedule === null && SupplierAccounts::needsSchedule($account)) {
            $schedule = CsiSchedule::scheduleForAccount($account);
        }

        // Both CSI-financed accounts need the schedule — it decides which
        // Exhibit A the invoice lands on, and CDW cannot infer it.
        if (SupplierAccounts::needsSchedule($account) && empty($schedule)) {
            return response()->json(
                Helper::formatStandardApiResponse('error', null, trans('admin/store/general.funding_lease_needs_schedule')),
                422
            );
        }

        $order->update([
            'funding_account' => $account,
            'lease_schedule' => SupplierAccounts::needsSchedule($account) ? $schedule : null,
        ] + (filled($validated['gl_code'] ?? null) ? ['gl_code' => trim($validated['gl_code'])] : [])
          + (filled($validated['purchase_order_id'] ?? null) ? ['purchase_order_id' => (int) $validated['purchase_order_id']] : []));

        // An approved order was only waiting on this; it goes now.
        $vendor = app(StoreOrderDecision::class)->sendIfReady($order, $request->user(), $request->boolean('cc_requester'));
        $outcome = StoreOrderDecision::outcome('approved', $vendor, 'funding_saved_');

        return response()->json(Helper::formatStandardApiResponse(
            'success',
            $this->row($order->fresh(['user', 'items', 'purchaseOrder'])) + ['vendor_send' => $vendor],
            $outcome['message']
        ));
    }

    /**
     * Point approved orders at the purchase order whose budget already
     * covers them.
     *
     * The old route to a budget was to pull orders into a fresh requisition,
     * which minted a second purchase order for devices an existing one had
     * been raised to buy. Naming the PO instead lets the request stand
     * against money that is already approved, and lets the PO show what is
     * being asked of it.
     */
    public function attach(Request $request): JsonResponse
    {
        $this->authorize('update', Requisition::class);

        $validated = $request->validate([
            'orders' => 'required|array|min:1',
            'orders.*' => 'integer|exists:store_orders,id',
            'purchase_order_id' => 'required|integer|exists:purchase_orders,id',
        ]);

        $purchaseOrder = PurchaseOrder::findOrFail($validated['purchase_order_id']);

        $orders = StoreOrder::with('items')
            ->whereIn('id', $validated['orders'])
            ->whereIn('status', ['approved', 'ordered'])
            ->get();

        if ($orders->isEmpty()) {
            return response()->json(
                Helper::formatStandardApiResponse('error', null, trans('admin/store/general.queue_nothing_approved')),
                422
            );
        }

        StoreOrder::whereIn('id', $orders->pluck('id'))
            ->update(['purchase_order_id' => $purchaseOrder->id]);

        // An approved order held for its purchase order goes now.
        $sends = $orders->where('status', 'approved')
            ->mapWithKeys(fn (StoreOrder $order) => [
                $order->reference() => app(StoreOrderDecision::class)->sendIfReady($order, $request->user()),
            ])
            ->filter()
            ->all();

        $purchaseOrder->load('storeOrders.items');

        return response()->json(Helper::formatStandardApiResponse('success', [
            'purchase_order' => $purchaseOrder->po_number,
            'budget' => (float) $purchaseOrder->budget,
            'attached' => $orders->count(),
            'requested_total' => $purchaseOrder->requestedTotal(),
            'orders' => $orders->map(fn (StoreOrder $order) => $order->reference())->all(),
            'vendor_sends' => $sends,
        ], trans('admin/store/general.queue_attached', [
            'count' => $orders->count(),
            'po' => $purchaseOrder->po_number,
        ])));
    }

    /**
     * Send approved orders to the vendor as one order request.
     *
     * Several orders become a single email and a single consolidated CSV —
     * one request for CDW's desk to key, sortable back into the ECU-STORE
     * references it came from.
     *
     * `test` sends the identical mail to the caller and nobody else, and
     * changes nothing: it is how the layout gets read before a rep ever
     * sees one. A real send is the moment the orders become committed and
     * every requester is told, so it is refused unless each order carries
     * the account CDW places it against.
     */
    public function sendVendor(Request $request): JsonResponse
    {
        $this->authorize('update', Requisition::class);

        $validated = $request->validate([
            'orders' => 'required|array|min:1',
            'orders.*' => 'integer|exists:store_orders,id',
            'test' => 'nullable|boolean',
            'cc_requester' => 'nullable|boolean',
        ]);

        $test = (bool) ($validated['test'] ?? false);

        $orders = StoreOrder::with('items.catalogItem.supplier', 'user')
            ->whereIn('id', $validated['orders'])
            ->where('status', 'approved')
            ->orderBy('id')
            ->get();

        $result = app(StoreVendorOrderDispatch::class)->send($orders, $request->user(), $test, $request->boolean('cc_requester'));

        if (! $result['sent']) {
            return response()->json(Helper::formatStandardApiResponse('error', null, $result['error']), 422);
        }

        return response()->json(Helper::formatStandardApiResponse('success', [
            'test' => $test,
            'recipients' => $result['recipients'],
            'cc' => $result['cc'],
            'count' => $orders->count(),
            'orders' => $orders->map(fn (StoreOrder $order) => $order->reference())->all(),
        ], $test
            ? trans('admin/store/general.vendor_send_test_sent', ['email' => $result['recipients'][0]])
            : trans('admin/store/general.vendor_send_sent', ['emails' => implode(', ', $result['recipients'])])));
    }

    /**
     * Record the vendor's quote for a store order that has gone out, and
     * optionally confirm it — the same two moves as the queue page, for an
     * agent reading the reps' replies rather than someone typing them in.
     */
    public function quote(Request $request, StoreOrder $order): JsonResponse
    {
        $this->authorize('update', Requisition::class);

        $validated = $request->validate([
            'quote_number' => 'nullable|string|max:191',
            'quote_total' => 'nullable|numeric|min:0',
            'quote_expires_at' => 'nullable|date',
            'confirm' => 'nullable|boolean',
            'quoted_lines' => 'nullable|array',
            'quoted_lines.*.id' => 'required|integer',
            'quoted_lines.*.quantity' => 'required|integer|min:0',
        ]);

        $result = app(StoreOrderQuote::class)->record($order, $validated, $request->boolean('confirm'));

        if ($result['error'] !== null) {
            return response()->json(Helper::formatStandardApiResponse('error', null, $result['error']), 422);
        }

        return response()->json(Helper::formatStandardApiResponse(
            'success',
            $this->row($order->fresh(['user', 'items', 'purchaseOrder'])),
            trans($request->boolean('confirm') ? 'admin/store/general.quote_confirmed' : 'admin/store/general.quote_recorded')
        ));
    }

    /**
     * One order as every reader of this API wants it: who asked, what for,
     * what it costs, and whether it can move.
     *
     * @return array<string, mixed>
     */
    private function row(StoreOrder $order): array
    {
        return [
            'id' => $order->id,
            'reference' => $order->reference(),
            'revision' => StoreOrderRevision::fingerprint($order),
            'status' => $order->status,
            'requester' => [
                'id' => $order->user_id,
                'name' => $order->user?->present()->fullName,
                'email' => $order->user?->email,
            ],
            'funding_account' => $order->funding_account,
            'lease_schedule' => $order->lease_schedule,
            'ready_for_vendor' => $order->readyForVendor(),
            'gl_code' => $order->gl_code,
            'notes' => $order->notes,
            'decision_notes' => $order->decision_notes,
            'purchase_order' => $order->purchaseOrder?->po_number,
            'total' => $order->total(),
            'created_at' => $order->created_at?->toDateTimeString(),
            'vendor_sent_at' => $order->vendor_sent_at?->toDateTimeString(),
            'display_status' => $order->displayStatus(),
            'quote_number' => $order->quote_number,
            'quote_total' => $order->quote_total !== null ? (float) $order->quote_total : null,
            'quote_expires_at' => $order->quote_expires_at?->format('Y-m-d'),
            'confirmed_at' => $order->confirmed_at?->format('Y-m-d H:i:s'),
            'items' => $order->items->map(fn ($line) => [
                'id' => $line->id,
                'catalog_item_id' => $line->catalog_item_id,
                'description' => $line->description,
                'quantity' => (int) $line->quantity,
                'unit_cost' => (float) $line->unit_cost,
                'line_total' => $line->lineTotal(),
            ])->all(),
        ];
    }

    /**
     * The vendor's order number for store orders they placed: raises the
     * vendor order under the purchase order they draw on, or reuses the one
     * already carrying that number. `purchase_order_id` is only needed when
     * neither the orders nor their lease schedule already name one.
     */
    public function vendorOrder(Request $request): JsonResponse
    {
        $this->authorize('update', Requisition::class);

        $validated = $request->validate([
            'orders' => 'required|array|min:1',
            'orders.*' => 'integer|exists:store_orders,id',
            'vendor_order_number' => 'required|string|max:191',
            'purchase_order_id' => 'nullable|integer|exists:purchase_orders,id',
        ]);

        $orders = StoreOrder::with('items.catalogItem.supplier', 'purchaseOrder')
            ->whereIn('id', $validated['orders'])
            ->orderBy('id')
            ->get();

        $purchaseOrder = isset($validated['purchase_order_id'])
            ? PurchaseOrder::find($validated['purchase_order_id'])
            : null;

        $result = app(StoreOrderVendorOrder::class)->record($orders, $validated['vendor_order_number'], $purchaseOrder);

        if (! $result['ok']) {
            return response()->json(Helper::formatStandardApiResponse('error', null, $result['error']), 422);
        }

        $order = $result['order'];

        return response()->json(Helper::formatStandardApiResponse('success', [
            'order_id' => $order->id,
            'order' => $order->order_number,
            'vendor_order_number' => $order->vendor_order_number,
            'purchase_order' => $order->purchaseOrder?->po_number,
            'created' => $result['created'],
            'store_orders' => $orders->map(fn (StoreOrder $o) => $o->reference())->all(),
        ], trans($result['created'] ? 'admin/store/general.vendor_order_recorded' : 'admin/store/general.vendor_order_already_recorded', [
            'number' => $order->order_number,
            'po' => $order->purchaseOrder?->po_number,
        ])));
    }

    public function shipment(Request $request, StoreOrder $order): JsonResponse
    {
        $this->authorize('update', Requisition::class);

        $validated = $request->validate([
            'status' => 'required|string|in:shipped,arrived',
            'tracking_number' => 'nullable|string|max:191',
            'serials' => 'nullable|array',
            'serials.*' => 'string|max:191',
        ]);

        if (! in_array($order->status, ['approved', 'ordered'], true)) {
            return response()->json(
                Helper::formatStandardApiResponse('error', null, trans('admin/store/general.shipment_wrong_state', ['status' => $order->status])),
                422
            );
        }

        $updates = ['status' => 'ordered'];

        if (! empty($validated['tracking_number'])) {
            $updates['tracking_number'] = $validated['tracking_number'];
        }

        if ($validated['status'] === 'shipped') {
            $updates['shipped_at'] = $order->shipped_at ?? now();
        } else {
            $updates['shipped_at'] = $order->shipped_at ?? now();
            $updates['arrived_at'] = $order->arrived_at ?? now();
        }

        $order->update($updates);

        StoreOrderNotifier::requester($order->load('items', 'user'), $validated['status'], [
            'tracking' => $order->tracking_number,
            'serials' => $validated['serials'] ?? [],
        ]);

        return response()->json(Helper::formatStandardApiResponse('success', [
            'id' => $order->id,
            'display_status' => $order->displayStatus(),
        ], null));
    }
}
