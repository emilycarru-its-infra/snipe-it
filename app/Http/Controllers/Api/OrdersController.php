<?php

namespace App\Http\Controllers\Api;

use App\Enums\ActionType;
use App\Helpers\Helper;
use App\Http\Controllers\Controller;
use App\Http\Requests\FilterRequest;
use App\Http\Transformers\OrdersTransformer;
use App\Models\Accessory;
use App\Models\Actionlog;
use App\Models\Asset;
use App\Models\AssetModel;
use App\Models\CatalogItem;
use App\Models\Company;
use App\Models\Component;
use App\Models\Consumable;
use App\Models\License;
use App\Models\Order;
use App\Models\OrderInvoice;
use App\Models\OrderItem;
use App\Models\OrderShipment;
use App\Models\PurchaseOrder;
use App\Services\Leasing\OkayToPay;
use App\Services\Leasing\OkayToPayEdits;
use App\Services\Leasing\OkayToPayFlow;
use App\Services\OrderAssetProvisioner;
use App\Services\OrderEtaRequest;
use App\Services\OrderRequesterNotifier;
use App\Services\OrderVendorNumber;
use App\Services\SupplierAccounts;
use App\Services\VendorOrderDispatch;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class OrdersController extends Controller
{
    /** What an ETA request may carry, shared by the single and web paths. */
    public const ETA_RULES = [
        'to' => 'nullable|array',
        'to.*' => 'email',
        'cc_users' => 'nullable|array',
        'cc_users.*' => 'integer|exists:users,id',
        'subject' => 'nullable|string|max:191',
        'note' => 'nullable|string|max:65535',
        'test' => 'nullable|boolean',
    ];

    /**
     * The line-item types the ingest endpoint accepts, mapped to their model.
     *
     * A vendor invoice is not all hardware. CDW bills cables, SSDs, security
     * locks, rack rails and endpoint-security seats on the same account as
     * laptops, and those have no serial and never become assets. Restricting
     * line items to assets meant every such invoice was dropped without a
     * record, so its whole subtotal read as an unexplained variance.
     *
     * @var array<string, class-string>
     */
    private const LINE_ITEM_TYPES = [
        'asset' => Asset::class,
        'accessory' => Accessory::class,
        'component' => Component::class,
        'consumable' => Consumable::class,
        'license' => License::class,
    ];

    /**
     * The table each line-item type is validated to exist in.
     *
     * @var array<string, string>
     */
    private const LINE_ITEM_TABLES = [
        'asset' => 'assets',
        'accessory' => 'accessories',
        'component' => 'components',
        'consumable' => 'consumables',
        'license' => 'licenses',
    ];

    /**
     * Display a listing of orders.
     */
    public function index(FilterRequest $request): array
    {
        $this->authorize('view', Order::class);

        $allowed_columns = [
            'id',
            'order_number',
            'status',
            'order_date',
            'expected_date',
            'received_date',
            'order_cost',
            'created_at',
        ];

        $orders = Order::with('supplier', 'company', 'adminuser', 'items.item', 'items.invoice', 'invoices')
            ->withCount('items as items_count');

        // This invokes the Searchable model trait scopeTextSearch
        if ($request->filled('filter') || $request->filled('search')) {
            $orders->TextSearch($request->input('filter') ? $request->input('filter') : $request->input('search'));
        }

        if ($request->filled('order_number')) {
            $orders->where('order_number', '=', $request->input('order_number'));
        }

        if ($request->filled('status')) {
            $orders->where('status', '=', $request->input('status'));
        }

        if ($request->filled('supplier_id')) {
            $orders->where('supplier_id', '=', $request->input('supplier_id'));
        }

        if ($request->filled('company_id')) {
            $orders->where('company_id', '=', $request->input('company_id'));
        }

        // Make sure the offset and limit are actually integers and do not exceed system limits
        $offset = ($request->input('offset') > $orders->count()) ? $orders->count() : app('api_offset_value');
        $limit = app('api_limit_value');

        $order = $request->input('order') === 'asc' ? 'asc' : 'desc';
        $sort = in_array($request->input('sort'), $allowed_columns) ? $request->input('sort') : 'created_at';

        $orders->orderBy($sort, $order);

        $total = $orders->count();
        $orders = $orders->skip($offset)->take($limit)->get();

        return (new OrdersTransformer)->transformOrders($orders, $total);
    }

    /**
     * Display the specified order.
     *
     * @param  int  $id
     */
    public function show($id): array
    {
        $this->authorize('view', Order::class);
        $order = Order::with('supplier', 'company', 'adminuser', 'items.item', 'items.invoice', 'invoices')->findOrFail($id);

        return (new OrdersTransformer)->transformOrder($order);
    }

    /**
     * Ingest an order pushed from an external procurement source — the CDW
     * orders webhook. Upserts the order, its invoice, its shipments and its
     * line items from a normalized payload in a single transaction.
     *
     * Idempotent: the order is keyed by order_number, the invoice by
     * invoice_number, each shipment by tracking_number and each line item by
     * its linked asset. A re-pushed webhook only fills gaps rather than
     * duplicating records.
     */
    /**
     * Take an identified unit off the order's planning line.
     *
     * An order is raised as a model line — "2 of this model" — and that line
     * is what provisions the serial-less assets. When the vendor invoice
     * finally names the serials, the ingest writes one line per asset. Left
     * alone the order then carries both, and its cost doubles: the same
     * devices counted once as planned and once as billed.
     *
     * So each identified unit comes off the planning line, which disappears
     * once every unit it stood for has arrived. A part shipment leaves the
     * remainder outstanding, which is what keeps an order honestly
     * 'partially_received' rather than complete.
     *
     * A planning line is only reduced when the arriving asset carries the
     * model it planned. If the two disagree the plan is left alone: guessing
     * which line a mismatched device came from would silently write off a
     * unit that is still owed.
     */
    private function absorbPlannedQuantity(Order $order, int $assetId, int $quantity): void
    {
        $modelId = Asset::withTrashed()->find($assetId)?->model_id;

        if (! $modelId) {
            return;
        }

        $planned = OrderItem::where('order_id', $order->id)
            ->where('item_type', AssetModel::class)
            ->where('item_id', $modelId)
            ->whereNull('invoice_id')
            ->orderBy('id')
            ->first();

        if (! $planned) {
            return;
        }

        $remaining = (int) $planned->quantity - $quantity;

        if ($remaining > 0) {
            $planned->quantity = $remaining;
            $planned->save();

            return;
        }

        $planned->delete();
    }

    /**
     * Delete one line item from an order.
     *
     * The order page can already do this, but only from a browser. The Orders
     * API is index/show, so nothing without a session could remove a line —
     * and lines are created unattended by the vendor webhook, which means
     * they can be created wrongly unattended too. Repairing one then needed a
     * person with a browser, because the app runs in a container with no
     * shell to run artisan in (the same reason the purchase-order provision
     * endpoint exists).
     *
     * The line must belong to the named order. A line id from a different
     * order is refused rather than silently deleted, so a stale id from an
     * earlier ingest cannot quietly damage an unrelated invoice.
     */
    public function destroyItem($order_id, $item_id): JsonResponse
    {
        $this->authorize('update', Order::class);

        $order = Order::findOrFail($order_id);
        $item = OrderItem::find($item_id);

        if (! $item || (int) $item->order_id !== (int) $order->id) {
            return response()->json(
                Helper::formatStandardApiResponse('error', null, trans('admin/orders/message.item.not_found')),
                404
            );
        }

        $item->delete();

        // Removing a line changes what is outstanding, so the order's derived
        // status has to be recomputed exactly as the ingest does after writing
        // lines — otherwise an order can stay 'shipped' on the strength of a
        // line that no longer exists.
        $order->recalculateStatus();

        return response()->json(Helper::formatStandardApiResponse('success', [
            'id' => (int) $item_id,
            'order_id' => (int) $order->id,
        ], trans('admin/orders/message.item.delete_success')));
    }

    public function ingest(Request $request): array
    {
        $this->authorize('create', Order::class);

        $data = $request->validate([
            'order_number' => 'required|string|max:191',
            'purchase_order_number' => 'nullable|string|max:191',
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'order_date' => 'nullable|date',
            'notes' => 'nullable|string|max:65535',
            'invoice' => 'nullable|array',
            'invoice.invoice_number' => 'required_with:invoice|string|max:191',
            'invoice.invoice_date' => 'nullable|date',
            'invoice.subtotal' => 'nullable|numeric',
            'invoice.tax_gst' => 'nullable|numeric',
            'invoice.tax_pst' => 'nullable|numeric',
            'invoice.shipping' => 'nullable|numeric',
            'invoice.total' => 'nullable|numeric',
            'invoice.invoice_type' => 'nullable|in:standard,credit,termination,buyout',
            'invoice.contract_reference' => 'nullable|string|max:191',
            // Financial adjustments (buyouts, terminations, credits) commit
            // or return money without shipping a device, so they carry no
            // asset line items.
            'items' => 'required_unless:invoice.invoice_type,buyout,credit,termination|array|min:1',
            // A line may name an asset the old way, name any other stocked
            // item type, or name nothing at all and carry only a description
            // — the last is how a one-off consumable or a service charge gets
            // onto an invoice so it reconciles. Anonymous lines are refused:
            // a line with neither a linked record nor a description is a
            // number no one can account for later.
            'items.*.asset_id' => 'nullable|integer|exists:assets,id',
            'items.*.item_type' => 'nullable|string|in:'.implode(',', array_keys(self::LINE_ITEM_TYPES)),
            'items.*.item_id' => 'nullable|integer',
            'items.*.description' => 'required_without_all:items.*.asset_id,items.*.item_id|nullable|string|max:65535',
            'items.*.quantity' => 'nullable|integer|min:1',
            'items.*.unit_cost' => 'nullable|numeric',
            'items.*.warranty_cost' => 'nullable|numeric',
            'items.*.tracking_number' => 'nullable|string|max:191',
            'items.*.tracking_carrier' => 'nullable|string|max:191',
            'items.*.shipped_date' => 'nullable|date',
        ]);

        // `exists` cannot be declared per line, because which table a line
        // points at is decided by its own item_type. Resolve each line to a
        // concrete [type, id] pair up front so a typo fails the request
        // rather than silently writing a dangling morph.
        $resolved = $this->resolveLineItemTargets($data['items'] ?? []);

        // Adjustment invoices move PO committed/remaining directly, which is
        // budget management, not order entry — gate them on the same
        // permission as budget allocations rather than orders.create alone.
        if (in_array($data['invoice']['invoice_type'] ?? null, ['buyout', 'credit', 'termination'], true)) {
            $this->authorize('budget_allocations.manage');
        }

        // Link to a purchase order only when one already exists under that
        // number — finance owns PO creation and budgets, so the webhook
        // never creates a budgetless PO that would skew the spend reports.
        $purchaseOrderId = empty($data['purchase_order_number'])
            ? null
            : PurchaseOrder::where('po_number', $data['purchase_order_number'])->value('id');

        $order = DB::transaction(function () use ($data, $purchaseOrderId, $resolved) {
            $order = Order::firstOrNew(['order_number' => $data['order_number']]);

            if (! $order->exists) {
                $order->status = 'ordered';
                $order->is_planned = false;
                $order->created_by = auth()->id();
            }

            $order->purchase_order_id = $purchaseOrderId ?? $order->purchase_order_id;
            $order->supplier_id = $data['supplier_id'] ?? $order->supplier_id;
            $order->order_date = $data['order_date'] ?? $order->order_date;
            $order->notes = $data['notes'] ?? $order->notes;

            // Stamp the fiscal year from the order date so order-FY
            // attribution (procurement dashboard + invoice approval queue)
            // works without a manual edit. Only fill when empty — never
            // override a value finance has already set.
            if (empty($order->fiscal_year) && ! empty($order->order_date)) {
                $order->fiscal_year = Helper::currentFiscalYear(Carbon::parse($order->order_date));
            }

            $order->save();

            $invoice = null;
            if (! empty($data['invoice'])) {
                // Accounts payable is told a purchase invoice's purchase order,
                // so a re-post that names none must not clear it.
                $invoicePurchaseOrderId = $purchaseOrderId ?? (OkayToPayFlow::isPurchase($order)
                    ? OrderInvoice::where('order_id', $order->id)
                        ->where('invoice_number', $data['invoice']['invoice_number'])->value('purchase_order_id')
                    : null);

                $invoice = OrderInvoice::updateOrCreate(
                    ['order_id' => $order->id, 'invoice_number' => $data['invoice']['invoice_number']],
                    [
                        'purchase_order_id' => $invoicePurchaseOrderId,
                        'invoice_date' => $data['invoice']['invoice_date'] ?? null,
                        'subtotal' => $data['invoice']['subtotal'] ?? 0,
                        'tax_gst' => $data['invoice']['tax_gst'] ?? 0,
                        'tax_pst' => $data['invoice']['tax_pst'] ?? 0,
                        'shipping' => $data['invoice']['shipping'] ?? 0,
                        'total' => $data['invoice']['total'] ?? 0,
                        'invoice_type' => $data['invoice']['invoice_type'] ?? 'standard',
                        'contract_reference' => $data['invoice']['contract_reference'] ?? null,
                    ]
                );
            }

            foreach ($data['items'] ?? [] as $index => $line) {
                [$itemType, $itemId] = $resolved[$index];

                // A tracking number identifies a shipment; lines that share
                // one collapse onto the same OrderShipment.
                $shipmentId = empty($line['tracking_number']) ? null : OrderShipment::updateOrCreate(
                    ['order_id' => $order->id, 'tracking_number' => $line['tracking_number']],
                    [
                        'tracking_carrier' => $line['tracking_carrier'] ?? null,
                        'shipped_date' => $line['shipped_date'] ?? null,
                    ]
                )->id;

                // The invoice belongs in the key, not just the payload. An
                // order is commonly billed across several invoices, and CDW
                // routinely bills equipment and its AppleCare separately
                // against the same serials — one invoice for four Mac minis and a
                // second for their AppleCare, on one order. Keyed on
                // order + asset alone, ingesting the second invoice moved the
                // existing lines onto it instead of adding new ones, so the
                // first invoice lost every line item and began reporting a
                // variance equal to its whole subtotal.
                // An unlinked line has no record to key on, so its description
                // carries the identity instead — otherwise every cable and
                // fee on one invoice would collapse into a single row and a
                // re-pushed webhook would overwrite the lot.
                $key = [
                    'order_id' => $order->id,
                    'invoice_id' => $invoice?->id,
                    'item_type' => $itemType,
                    'item_id' => $itemId,
                ];

                if ($itemId === null) {
                    $key['description'] = $line['description'];
                }

                $lineItem = OrderItem::updateOrCreate(
                    $key,
                    [
                        'purchase_order_id' => $purchaseOrderId,
                        'shipment_id' => $shipmentId,
                        'description' => $line['description'] ?? null,
                        'quantity' => $line['quantity'] ?? 1,
                        'unit_cost' => $line['unit_cost'] ?? 0,
                        'warranty_cost' => $line['warranty_cost'] ?? 0,
                    ]
                );

                // Only a newly created asset line takes stock off the plan.
                // A re-posted invoice must not decrement twice, and a vendor
                // re-sending an invoice is routine.
                if ($lineItem->wasRecentlyCreated && $itemType === Asset::class && $itemId) {
                    $this->absorbPlannedQuantity($order, (int) $itemId, (int) ($line['quantity'] ?? 1));
                }
            }

            $order->recalculateStatus();

            return $order;
        });

        $order = Order::with('supplier', 'company', 'adminuser', 'items.item', 'items.invoice', 'invoices')
            ->findOrFail($order->id);

        $this->notifyStoreRequesters($order, $data);

        // A lease invoice queues its OK to pay to the lessor the moment it
        // lands. Never allowed to fail the ingest: the invoice is the record.
        if (! empty($data['invoice'])) {
            try {
                $invoice = $order->invoices->firstWhere('invoice_number', $data['invoice']['invoice_number']);
                if ($invoice) {
                    app(OkayToPay::class)->consider($invoice);
                }
            } catch (\Throwable $e) {
                Log::warning('OK to pay: could not consider invoice '.$data['invoice']['invoice_number'].': '.$e->getMessage());
            }
        }

        return Helper::formatStandardApiResponse(
            'success',
            (new OrdersTransformer)->transformOrder($order),
            'Order '.$order->order_number.' ingested.'
        );
    }

    /**
     * Resolve each submitted line to the [morph class, id] pair it will be
     * written with, refusing anything that does not exist.
     *
     * `asset_id` stays the shorthand it has always been — the CDW listener
     * and the store shipment flow both send it — and is equivalent to an
     * explicit `item_type: asset`. A line naming neither is stored unlinked,
     * carrying only its description and cost, which is how a consumable or a
     * one-off service charge gets onto an invoice at all.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array{0: ?string, 1: ?int}>
     */
    private function resolveLineItemTargets(array $items): array
    {
        $resolved = [];

        foreach ($items as $index => $line) {
            $type = $line['item_type'] ?? (isset($line['asset_id']) ? 'asset' : null);
            $id = $line['item_id'] ?? $line['asset_id'] ?? null;

            if ($type === null || $id === null) {
                $resolved[$index] = [null, null];

                continue;
            }

            $table = self::LINE_ITEM_TABLES[$type];

            if (! DB::table($table)->where('id', $id)->whereNull('deleted_at')->exists()) {
                throw ValidationException::withMessages([
                    "items.{$index}.item_id" => trans('admin/orders/message.item.ingest_not_found', [
                        'type' => $type,
                        'id' => $id,
                    ]),
                ]);
            }

            $resolved[$index] = [self::LINE_ITEM_TYPES[$type], (int) $id];
        }

        return $resolved;
    }

    /**
     * Tell whoever asked for this that it has shipped.
     *
     * A store request that was folded into a bulk requisition used to go quiet
     * here: the shipment lands, assets are created, and the person waiting for a
     * laptop hears nothing until it appears on a desk. The chain back to them
     * runs through the purchase order — the vendor quotes it on the shipment,
     * the requisition carries it, and the store orders hang off the requisition.
     *
     * Fire and forget, like every other store notification: a mail hiccup must
     * not fail a webhook, because the shipment record is the truth and the email
     * is a courtesy on top of it.
     *
     * @param  array<string, mixed>  $data
     */
    private function notifyStoreRequesters(Order $order, array $data): void
    {
        if (! $order->purchase_order_id) {
            return;
        }

        $serials = collect($data['items'] ?? [])
            ->pluck('asset_id')
            ->filter()
            ->pipe(fn ($ids) => $ids->isEmpty() ? collect() : Asset::whereIn('id', $ids)->pluck('serial'))
            ->filter()
            ->values()
            ->all();

        $tracking = collect($data['items'] ?? [])->pluck('tracking_number')->filter()->first();

        $hasShipment = filled($tracking)
            || collect($data['items'] ?? [])->contains(fn ($line) => ! empty($line['shipped_date']))
            || $order->shipments()->whereNotNull('shipped_date')->exists();
        if ($hasShipment) {
            app(OrderRequesterNotifier::class)->shipped($order, array_filter([
                'tracking' => $tracking ?: $order->shipments()->whereNotNull('tracking_number')->value('tracking_number'),
                'serials' => $serials,
            ]));
        }
    }

    /**
     * Raise a vendor order under a purchase order.
     *
     * A purchase order is a budget; the orders under it are what the vendor is
     * sent, one per wave. Promotion raises the first from the requisition;
     * this raises the rest — a script drawing a quarter's refresh from the
     * capital request, an agent answering a store batch — from catalog rows
     * and quantities, with free-form lines for freight, fees and builds nobody
     * has priced. Part numbers come from the catalog unless given.
     *
     * The devices are provisioned as they are on promotion, so the shipment
     * webhook has something to claim; `provision: false` skips that for an
     * order of soft cost only.
     */
    public function raise(Request $request, $purchaseOrderId): JsonResponse
    {
        $this->authorize('create', Order::class);

        $purchaseOrder = PurchaseOrder::findOrFail($purchaseOrderId);

        $validated = $request->validate([
            'order_number' => 'nullable|string|max:191',
            'order_date' => 'nullable|date',
            'notes' => 'nullable|string|max:65535',
            'funding_account' => 'nullable|string|in:'.implode(',', SupplierAccounts::keys()),
            'lease_schedule' => 'nullable|string|max:191',
            'provision' => 'nullable|boolean',
            'items' => 'required|array|min:1',
            'items.*.catalog_item_id' => 'nullable|integer|exists:catalog_items,id',
            'items.*.description' => 'nullable|string|max:191',
            'items.*.vendor_sku' => 'nullable|string|max:191',
            'items.*.mfr_part_number' => 'nullable|string|max:191',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_cost' => 'required|numeric|min:0',
            'items.*.warranty_cost' => 'nullable|numeric|min:0',
            'items.*.unit_of_measure' => 'nullable|string|max:16',
        ]);

        $catalog = CatalogItem::whereIn('id', array_filter(array_column($validated['items'], 'catalog_item_id')))
            ->get()->keyBy('id');

        foreach ($validated['items'] as $index => $line) {
            if (blank($line['description'] ?? null) && ! $catalog->has($line['catalog_item_id'] ?? 0)) {
                return response()->json(Helper::formatStandardApiResponse('error', null, [
                    'items.'.$index.'.description' => [trans('admin/orders/general.raise_line_needs_description')],
                ]), 422);
            }
        }

        // Numbered for the purchase order and its place in the sequence, because
        // that is the only identifier that exists at this moment; the vendor's
        // own number replaces it when they place the order.
        $sequence = $purchaseOrder->orders()->count() + 1;

        $order = DB::transaction(function () use ($purchaseOrder, $validated, $catalog, $sequence) {
            $order = new Order;
            $order->order_number = $validated['order_number'] ?? ($purchaseOrder->po_number.'-'.$sequence);
            $order->purchase_order_id = $purchaseOrder->id;
            $order->supplier_id = $purchaseOrder->supplier_id;
            $order->company_id = $purchaseOrder->company_id;
            $order->fiscal_year = $purchaseOrder->fiscal_year;
            $order->order_date = $validated['order_date'] ?? now()->toDateString();
            $order->status = 'ordered';
            $order->is_planned = false;
            $order->notes = $validated['notes'] ?? null;
            $order->funding_account = $validated['funding_account'] ?? null;
            $order->lease_schedule = $validated['lease_schedule'] ?? null;
            $order->created_by = auth()->id();
            $order->save();

            foreach ($validated['items'] as $line) {
                $source = $catalog->get($line['catalog_item_id'] ?? null);
                $modelId = $source?->model_id;

                OrderItem::create([
                    'order_id' => $order->id,
                    'purchase_order_id' => $purchaseOrder->id,
                    'item_type' => $modelId ? AssetModel::class : null,
                    'item_id' => $modelId,
                    'catalog_item_id' => $source?->id,
                    'description' => $line['description'] ?? $source?->name,
                    'vendor_sku' => $line['vendor_sku'] ?? $source?->vendor_sku,
                    'mfr_part_number' => $line['mfr_part_number'] ?? $source?->mfr_part_number,
                    'quantity' => (int) $line['quantity'],
                    'unit_of_measure' => $line['unit_of_measure'] ?? 'EA',
                    'unit_cost' => (float) $line['unit_cost'],
                    'warranty_cost' => isset($line['warranty_cost']) ? (float) $line['warranty_cost'] : null,
                ]);
            }

            return $order;
        });

        if ($validated['provision'] ?? true) {
            try {
                app(OrderAssetProvisioner::class)->provision($order->load('items', 'purchaseOrder'));
            } catch (\Throwable $e) {
                Log::error('Order '.$order->id.' provisioning failed: '.$e->getMessage());
            }
        }

        $order->load('supplier', 'company', 'adminuser', 'purchaseOrder', 'items.item', 'items.catalogItem', 'invoices');

        return response()->json(Helper::formatStandardApiResponse(
            'success',
            (new OrdersTransformer)->transformOrder($order),
            trans('admin/orders/general.raised', ['order' => $order->order_number, 'po' => $purchaseOrder->po_number])
        ));
    }

    /**
     * Put the order to the vendor, recording the account and quote it goes
     * with. The same send the order page makes, minus the browser; a test send
     * (`test: true`) reaches only the caller and stamps nothing. The gates are
     * the dispatch's — see {@see VendorOrderDispatch::send()}.
     */
    /**
     * Receive line items on an order.
     *
     * Receiving was a browser form only, which is fine for a shipment landing
     * on the dock and useless for the thing that actually accumulates: orders
     * delivered long ago that nobody ever ticked off, sitting open and making
     * the open-orders list a mix of real commitments and paperwork.
     *
     * Omitting `items` receives every line still open. Naming them in `items`
     * receives those — and an *empty* `items` is a caller who meant to name
     * lines and computed none, so it receives nothing rather than silently
     * meaning "all of them". The two readings differ by a whole order.
     *
     * `adjust_stock` false records the receipt without moving consumable
     * stock — for an order whose consumables were used up before anyone
     * thought to close it, where a stock bump would invent inventory.
     */
    public function receive(Request $request, $orderId): JsonResponse
    {
        $this->authorize('update', Order::class);

        $validated = $request->validate([
            'items' => 'nullable|array',
            'items.*' => 'integer',
            'adjust_stock' => 'nullable|boolean',
        ]);

        $order = Order::findOrFail($orderId);
        $adjustStock = (bool) ($validated['adjust_stock'] ?? true);

        // `items` absent means every open line; `items` present means exactly
        // those, empty list included. Treating [] as "everything" turns a
        // caller's empty selection into receiving the whole order.
        $named = $request->has('items') ? ($validated['items'] ?? []) : null;

        if ($named === []) {
            return response()->json(Helper::formatStandardApiResponse(
                'error',
                null,
                trans('admin/orders/message.item.no_items_named')
            ), 200);
        }

        // A named line that invoicing already marked received is still
        // confirmed by the person naming it, so an OK to pay can count it.
        if ($named !== null) {
            $order->items()->whereIn('id', $named)->whereNotNull('received_at')->get()
                ->each(fn (OrderItem $item) => $item->confirmReceived($adjustStock));
        }

        $lines = $order->items()
            ->when($named !== null, fn ($query) => $query->whereIn('id', $named))
            ->whereNull('received_at')
            ->get();

        if ($lines->isEmpty()) {
            return response()->json(Helper::formatStandardApiResponse(
                'error',
                null,
                trans('admin/orders/message.item.nothing_to_receive')
            ), 200);
        }

        $received = $lines->filter(fn (OrderItem $item) => $item->markReceived($adjustStock))->count();

        $order->refresh();

        return response()->json(Helper::formatStandardApiResponse('success', [
            'order' => $order->order_number,
            'received' => $received,
            'stock_adjusted' => $adjustStock,
            'status' => $order->status,
            'items_open' => $order->items()->whereNull('received_at')->count(),
        ], trans('admin/orders/message.item.receive_success')));
    }

    /**
     * Link an order to the purchase order it was really raised under, or
     * unlink it with null. Its line items and invoices follow, because each
     * carries its own purchase_order_id and a budget read per line would
     * otherwise still count them against the old one. Planning state is left
     * alone: this only links, and converting a planned order stays the edit
     * form's decision.
     */
    public function purchaseOrder(Request $request, $orderId): JsonResponse
    {
        $this->authorize('update', Order::class);

        try {
            $validated = $request->validate([
                'purchase_order_id' => 'present|nullable|integer|exists:purchase_orders,id,deleted_at,NULL',
            ]);
        } catch (ValidationException $e) {
            return response()->json(Helper::formatStandardApiResponse('error', null, $e->errors()), 422);
        }

        $order = Order::findOrFail($orderId);
        abort_unless(Company::isCurrentUserHasAccess($order), 404);
        $target = $validated['purchase_order_id'] ?? null;

        // The bulk updates below do not go through the models.
        $order = OkayToPayEdits::during([$order->id], function () use ($order, $target, $request) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $from = $order->purchase_order_id;

            $order->purchase_order_id = $target;
            $order->save();
            $items = $order->items()->update(['purchase_order_id' => $target]);
            $invoices = $order->invoices()->update(['purchase_order_id' => $target]);

            $poLabel = fn ($id) => $id ? (PurchaseOrder::withTrashed()->whereKey($id)->value('po_number') ?? '#'.$id)
                : trans('admin/orders/message.purchase_order.none');
            $log = new Actionlog;
            $log->item_type = Order::class;
            $log->item_id = $order->id;
            $log->setAttribute('created_by', $request->user()->id);
            if ($target) {
                $log->target_type = PurchaseOrder::class;
                $log->target_id = $target;
            }
            $log->note = trans('admin/orders/message.purchase_order.log_note', [
                'from' => $poLabel($from), 'to' => $poLabel($target), 'items' => $items, 'invoices' => $invoices,
            ]);
            $log->log_meta = json_encode(['purchase_order_id' => ['old' => $from, 'new' => $target]]);
            $log->logaction(ActionType::Update);

            return $order;
        });

        $order = Order::with('supplier', 'company', 'adminuser', 'purchaseOrder', 'items.item', 'items.invoice', 'invoices')
            ->findOrFail($order->id);

        return response()->json(Helper::formatStandardApiResponse(
            'success',
            (new OrdersTransformer)->transformOrder($order),
            $target
                ? trans('admin/orders/message.purchase_order.linked', ['po' => $order->purchaseOrder?->po_number])
                : trans('admin/orders/message.purchase_order.unlinked')
        ));
    }

    /**
     * Record the vendor's order number, change it, or clear it with null.
     * Their number becomes the order's address and its `order_number` —
     * see {@see OrderVendorNumber} — while our interim number keeps opening
     * the order. Nothing else about the vendor loop moves: recording the
     * number from the order page also accepts the quote, and that stays
     * the vendor-response step's decision.
     */
    public function vendorOrder(Request $request, $orderId): JsonResponse
    {
        $this->authorize('update', Order::class);

        try {
            $validated = $request->validate([
                'vendor_order_number' => 'present|nullable|string|max:191',
            ]);
        } catch (ValidationException $e) {
            return response()->json(Helper::formatStandardApiResponse('error', null, $e->errors()), 422);
        }

        $order = Order::findOrFail($orderId);
        abort_unless(Company::isCurrentUserHasAccess($order), 404);
        $target = $validated['vendor_order_number'] ?? null;

        $order = DB::transaction(function () use ($order, $target, $request) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $change = app(OrderVendorNumber::class)->assign($order, $target);

            if (! $order->isDirty()) {
                return $order;
            }

            $order->save();

            $none = trans('admin/orders/message.vendor_order.none');
            $log = new Actionlog;
            $log->item_type = Order::class;
            $log->item_id = $order->id;
            $log->setAttribute('created_by', $request->user()->id);
            $log->note = trans('admin/orders/message.vendor_order.log_note', [
                'from' => $change['old'] ?? $none,
                'to' => $change['new'] ?? $none,
                'order_from' => $change['order_number_old'] ?? $none,
                'order_to' => $change['order_number_new'] ?? $none,
            ]);
            $log->log_meta = json_encode([
                'vendor_order_number' => ['old' => $change['old'], 'new' => $change['new']],
                'order_number' => ['old' => $change['order_number_old'], 'new' => $change['order_number_new']],
            ]);
            $log->logaction(ActionType::Update);

            return $order;
        });

        $order = Order::with('supplier', 'company', 'adminuser', 'purchaseOrder', 'items.item', 'items.invoice', 'invoices')
            ->findOrFail($order->id);

        return response()->json(Helper::formatStandardApiResponse(
            'success',
            (new OrdersTransformer)->transformOrder($order),
            $order->vendor_order_number
                ? trans('admin/orders/message.vendor_order.set', ['number' => $order->vendor_order_number])
                : trans('admin/orders/message.vendor_order.cleared')
        ));
    }

    /** Receive exactly one tracked package, independently of invoice acceptance. */
    public function receiveShipment(Request $request, $orderId, $shipmentId): JsonResponse
    {
        $this->authorize('update', Order::class);
        $validated = $request->validate([
            'tracking_number' => 'required|string|max:191',
            'received_date' => 'sometimes|date_format:Y-m-d|before_or_equal:today',
        ]);

        return DB::transaction(function () use ($orderId, $shipmentId, $validated) {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            abort_if($order->status === 'cancelled' || $order->is_planned, 422);
            $shipment = $order->shipments()->whereKey($shipmentId)->lockForUpdate()->first();
            abort_unless($shipment, 404);
            abort_unless(hash_equals((string) $shipment->tracking_number, $validated['tracking_number']), 409);
            $lines = $shipment->items()->lockForUpdate()->get();
            abort_if($lines->contains(fn ($line) => (int) $line->order_id !== (int) $order->id), 409);
            $open = $lines->whereNull('received_at')->count();
            if (is_null($shipment->received_date)) {
                $shipment->received_date = $validated['received_date'] ?? now()->toDateString();
                $shipment->save();
            }
            $shipment->receive();
            $order->recalculateStatus();
            $order->refresh();
            if ($order->status === 'received' && is_null($order->received_date)) {
                $order->received_date = $order->shipments()->max('received_date') ?? now()->toDateString();
                $order->save();
            }

            return response()->json(Helper::formatStandardApiResponse('success', [
                'order_id' => $order->id,
                'shipment_id' => $shipment->id,
                'tracking_number' => $shipment->tracking_number,
                'received_date' => $shipment->received_date->toDateString(),
                'received_item_ids' => $lines->pluck('id')->values()->all(),
                'newly_received' => $open,
                'status' => $order->fresh()->status,
            ], trans('admin/orders/message.shipment.receive_success')));
        });
    }

    public function sendVendor(Request $request, $orderId): JsonResponse
    {
        $this->authorize('update', Order::class);

        $validated = $request->validate([
            'quote_number' => 'nullable|string|max:191',
            'quote_total' => 'nullable|numeric|min:0',
            'quote_expires_at' => 'nullable|date',
            'funding_account' => 'nullable|string|in:'.implode(',', SupplierAccounts::keys()),
            'lease_schedule' => 'nullable|string|max:191',
            'order_cc' => 'nullable|string|max:65535',
            'cc_users' => 'nullable|array',
            'cc_users.*' => 'integer|exists:users,id',
            'test' => 'nullable|boolean',
            'quoted_lines' => 'nullable|array',
            'quoted_lines.*.id' => 'required|integer',
            'quoted_lines.*.quantity' => 'required|integer|min:0',
        ]);

        $order = Order::findOrFail($orderId);
        $test = (bool) ($validated['test'] ?? false);

        $result = app(VendorOrderDispatch::class)->send($order, $request->user(), $validated, $test);

        if (! $result['sent']) {
            return response()->json(Helper::formatStandardApiResponse('error', null, $result['error']), 422);
        }

        return response()->json(Helper::formatStandardApiResponse('success', [
            'test' => $test,
            'recipients' => $result['recipients'],
            'order' => $order->order_number,
            'purchase_order' => $order->purchaseOrder?->po_number,
            'vendor_stage' => $order->fresh()->vendorStage(),
        ], $test
            ? trans('admin/store/general.vendor_send_test_sent', ['email' => $result['recipients'][0]])
            : trans('admin/store/general.vendor_send_sent', ['emails' => implode(', ', $result['recipients'])])));
    }

    /**
     * Record the vendor's answer, and ours to it — `changes`, `confirm` or
     * `order_number`, the loop their rep set out — or `sent`, a send that was
     * made outside the app, dated with `vendor_sent_at`, so the loop can be
     * joined from there. A `confirm` with `notify_vendor: true` emails the
     * acceptance — the order again, at the quoted prices — to the reps.
     */
    public function vendorResponse(Request $request, $orderId): JsonResponse
    {
        $this->authorize('update', Order::class);

        $validated = $request->validate([
            'step' => 'required|string|in:sent,changes,confirm,order_number',
            'vendor_sent_at' => 'nullable|date',
            'funding_account' => 'nullable|string|in:'.implode(',', SupplierAccounts::keys()),
            'lease_schedule' => 'nullable|string|max:191',
            'vendor_changes_notes' => 'nullable|string|max:65535',
            'quote_number' => 'nullable|string|max:191',
            'quote_total' => 'nullable|numeric|min:0',
            'quote_expires_at' => 'nullable|date',
            'vendor_order_number' => 'nullable|string|max:191',
            'notify_vendor' => 'nullable|boolean',
            'quoted_lines' => 'nullable|array',
            'quoted_lines.*.id' => 'required|integer',
            'quoted_lines.*.quantity' => 'required|integer|min:0',
        ]);

        $order = Order::findOrFail($orderId);

        $result = app(VendorOrderDispatch::class)->respond(
            $order,
            $validated['step'],
            $validated,
            (bool) ($validated['notify_vendor'] ?? false)
        );

        if (! $result['ok']) {
            return response()->json(Helper::formatStandardApiResponse('error', null, $result['error']), 422);
        }

        return response()->json(Helper::formatStandardApiResponse('success', [
            'order' => $order->order_number,
            'purchase_order' => $order->purchaseOrder?->po_number,
            'vendor_stage' => $result['stage'],
            'recipients' => $result['recipients'],
            'quote_number' => $order->quote_number,
            'quote_total' => $order->quote_total,
            'quote_confirmed_at' => $order->quote_confirmed_at?->toDateTimeString(),
            'vendor_order_number' => $order->vendor_order_number,
        ], $result['message']));
    }

    /**
     * Who an ETA request would reach and what it would say, without sending —
     * so a script or agent can check the addressing before it chases.
     */
    public function etaRequestPreview(Request $request, $orderId): JsonResponse
    {
        $this->authorize('update', Order::class);

        $order = Order::findOrFail($orderId);

        return response()->json(Helper::formatStandardApiResponse('success',
            app(OrderEtaRequest::class)->preview($order, $request->user())));
    }

    /**
     * Ask the vendor where an order is: "What is the ETA for order X?" to the
     * supplier's reps, the team copied, replies to the caller. `to` replaces
     * the reps, `cc_users` adds people, `subject` and `note` change the
     * wording, `test` sends to the caller alone and records nothing.
     */
    public function etaRequest(Request $request, $orderId): JsonResponse
    {
        $this->authorize('update', Order::class);

        $validated = $request->validate(self::ETA_RULES);
        $order = Order::findOrFail($orderId);
        $test = (bool) ($validated['test'] ?? false);

        $result = app(OrderEtaRequest::class)->send($order, $request->user(), $validated, $test);

        if (! $result['sent']) {
            return response()->json(Helper::formatStandardApiResponse('error', null, $result['error']), 422);
        }

        $order->refresh();

        return response()->json(Helper::formatStandardApiResponse('success', [
            'test' => $test,
            'order' => $order->order_number,
            'reference' => $order->etaReference(),
            'to' => $result['to'],
            'cc' => $result['cc'],
            'last_eta_request_at' => Helper::getFormattedDateObject($order->eta_requested_at, 'datetime'),
            'eta_request_count' => (int) $order->eta_request_count,
        ], $test
            ? trans('admin/orders/general.eta_request_test_sent', ['email' => $result['to'][0] ?? ''])
            : trans('admin/orders/general.eta_request_sent', ['emails' => implode(', ', $result['to'])])));
    }

    /**
     * The same ask for several orders at once — one email per order, each to
     * its own supplier. An order that cannot go is reported, not fatal.
     */
    public function etaRequestBulk(Request $request): JsonResponse
    {
        $this->authorize('update', Order::class);

        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:orders,id',
            'cc_users' => 'nullable|array',
            'cc_users.*' => 'integer|exists:users,id',
            'note' => 'nullable|string|max:65535',
            'test' => 'nullable|boolean',
        ]);

        $test = (bool) ($validated['test'] ?? false);
        $service = app(OrderEtaRequest::class);
        $results = [];

        foreach (Order::whereIn('id', $validated['ids'])->get() as $order) {
            $result = $service->send($order, $request->user(), $validated, $test);
            $results[] = [
                'id' => $order->id,
                'order' => $order->order_number,
                'sent' => $result['sent'],
                'to' => $result['to'],
                'cc' => $result['cc'],
                'error' => $result['error'],
            ];
        }

        $sent = collect($results)->where('sent', true)->count();

        return response()->json(Helper::formatStandardApiResponse('success', [
            'test' => $test,
            'results' => $results,
        ], trans('admin/orders/general.eta_request_bulk_result', ['sent' => $sent, 'failed' => count($results) - $sent])));
    }
}
