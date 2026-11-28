<?php

namespace App\Http\Controllers\Api;

use App\Helpers\Helper;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Order;
use App\Models\Requisition;
use App\Models\StoreOrder;
use App\Services\ArrivalAllocator;
use App\Services\OrdersBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * The orders board and the allocation page over the API. Both answer from
 * the services the pages use, so a review reads exactly what staff see.
 */
class OrdersBoardController extends Controller
{
    public function index(): JsonResponse
    {
        $this->authorize('view', Order::class);

        $board = OrdersBoard::build();
        $store = fn (StoreOrder $order) => [
            'id' => $order->id,
            'reference' => $order->reference(),
            'status' => $order->status,
            'total' => OrdersBoard::storeTotal($order),
        ];
        $order = fn (Order $order) => [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'display_number' => $order->primaryNumber(),
            'status' => $order->status,
            'supplier' => $order->supplier?->name,
            'total' => OrdersBoard::orderTotal($order),
        ];

        return response()->json(Helper::formatStandardApiResponse('success', [
            'approvals' => $board['approvals']->map($store)->values()->all(),
            'unsent' => $board['unsent']->map($store)->values()->all(),
            'with_vendor' => $board['withVendor']->map($store)->values()->all(),
            'sent_requisitions' => $board['sentRequisitions']->map(fn (Requisition $requisition) => [
                'id' => $requisition->id,
                'requisition_number' => $requisition->requisition_number,
                'title' => $requisition->title,
                'total' => (float) $requisition->vendorTotal(),
            ])->values()->all(),
            'ordered' => $board['ordered']->map($order)->values()->all(),
            'arriving' => $board['arriving']->map($order)->values()->all(),
            'allocate_count' => $board['allocateCount'],
            'allocate' => $board['allocate']->map(fn (array $group) => [
                'order' => $group['order'] ? $order($group['order']) : null,
                'assets' => $group['assets']->map(fn (Asset $asset) => $this->assetJson($asset))->values()->all(),
            ])->values()->all(),
            'done_count' => $board['doneCount'],
            'done' => $board['done']->map($order)->values()->all(),
        ], null));
    }

    /** Arrivals with nobody, and the waiting requests each could fill, oldest first. */
    public function unmatched(ArrivalAllocator $allocator): JsonResponse
    {
        $this->authorize('view', Order::class);

        $arrivals = $allocator->unallocatedArrivals();
        $waiting = $allocator->waitingRequests();

        return response()->json(Helper::formatStandardApiResponse('success', [
            'total' => $arrivals->count(),
            'arrivals' => $arrivals->map(fn (Asset $asset) => $this->assetJson($asset) + [
                'candidate_ids' => $waiting->where('model_id', $asset->model_id)->pluck('id')->values()->all(),
            ])->values()->all(),
            'waiting' => $waiting->map(fn (Asset $asset) => $this->assetJson($asset))->values()->all(),
        ], null));
    }

    /** Give an arrival to a waiting request, with the same limits as the page. */
    public function allocate(Request $request, ArrivalAllocator $allocator): JsonResponse
    {
        $this->authorize('update', Order::class);

        $data = $request->validate([
            'arrival_id' => 'required|integer|exists:assets,id',
            'waiting_id' => 'required|integer|exists:assets,id',
        ]);

        $arrival = Asset::findOrFail($data['arrival_id']);
        if (! $allocator->isUnallocatedArrival($arrival)) {
            return response()->json(Helper::formatStandardApiResponse('error', null, trans('admin/orders/general.allocate_not_arrival')));
        }

        try {
            $asset = $allocator->allocate($arrival, Asset::findOrFail($data['waiting_id']))['asset'];
        } catch (InvalidArgumentException $e) {
            return response()->json(Helper::formatStandardApiResponse('error', null, $e->getMessage()));
        }

        return response()->json(Helper::formatStandardApiResponse('success', $this->assetJson($asset),
            trans('admin/orders/general.allocated', ['tag' => $asset->asset_tag])));
    }

    private function assetJson(Asset $asset): array
    {
        return [
            'id' => $asset->id,
            'asset_tag' => $asset->asset_tag,
            'name' => $asset->name,
            'serial' => $asset->serial,
            'model_id' => $asset->model_id,
            'model' => $asset->model?->name,
            'status' => $asset->status?->name,
            'order_number' => $asset->order_number,
            'location_id' => $asset->rtd_location_id,
            'created_at' => $asset->created_at?->toIso8601String(),
        ];
    }
}
