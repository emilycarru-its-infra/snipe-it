<?php

namespace App\Http\Controllers\Api;

use App\Helpers\Helper;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\DeploymentItem;
use App\Models\DeploymentWave;
use App\Models\Location;
use App\Models\Order;
use App\Services\Deployments\StorageInventory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The storage page over the API: what every room holds, moving devices, and
 * which rooms are storage. Both read and write through StorageInventory.
 */
class StorageController extends Controller
{
    public function __construct(private StorageInventory $storage) {}

    public function index(): JsonResponse
    {
        // The page needs both: it names the orders devices came on.
        $this->authorize('view', Order::class);
        $this->authorize('deployments.view');

        $overview = $this->storage->overview();
        $staged = fn (int $id) => $overview['staged']->get($id, collect())
            ->map(fn (DeploymentItem $item) => $this->stagedJson($item))->values()->all();
        $shelf = fn (int $id) => $overview['shelf']->get($id, collect())
            ->map(fn (Asset $asset) => $this->assetJson($asset))->values()->all();

        return response()->json(Helper::formatStandardApiResponse('success', [
            'shelf_total' => $overview['shelf']->flatten(1)->count(),
            'staged_total' => $overview['staged']->flatten(1)->count(),
            // Staged devices no room has claimed, and shelf devices whose
            // record has no location, which no room card can show.
            'unassigned' => ['staged' => $staged(0), 'shelf' => $shelf(0)],
            'rooms' => $overview['rooms']->map(fn (Location $room) => [
                'id' => $room->id,
                'name' => $room->name,
                'capacity' => $room->storage_capacity === null ? null : (int) $room->storage_capacity,
                'show_in_storage' => (bool) $room->show_in_storage,
                'staged' => $staged($room->id),
                'shelf' => $shelf($room->id),
            ])->values()->all(),
            'config' => [
                'rooms' => $overview['configRooms']->map(fn (Location $room) => [
                    'location_id' => $room->id,
                    'name' => $room->name,
                    'capacity' => $room->storage_capacity === null ? null : (int) $room->storage_capacity,
                ])->values()->all(),
                'waves' => $overview['configWaves']->map(fn (DeploymentWave $wave) => [
                    'id' => $wave->id,
                    'name' => $wave->name,
                    'location_id' => $wave->storage_location_id,
                ])->values()->all(),
            ],
        ], null));
    }

    /** Move one shelf device. A checked-out device stays with its holder. */
    public function move(Request $request): JsonResponse
    {
        $this->authorize('deployments.edit');

        $data = $request->validate([
            'asset_id' => 'required|integer|exists:assets,id',
            'location_id' => 'required|integer|exists:locations,id',
        ]);

        $asset = Asset::findOrFail($data['asset_id']);
        if ($asset->assigned_to !== null) {
            return response()->json(Helper::formatStandardApiResponse('error', null, trans('admin/deployments/general.storage_move_assigned')));
        }

        $this->storage->moveAsset($asset, (int) $data['location_id']);

        return response()->json(Helper::formatStandardApiResponse('success', $this->assetJson($asset->fresh('model')),
            trans('admin/deployments/general.storage_moved', ['tag' => $asset->asset_tag])));
    }

    /** Put staged wave devices in a room. */
    public function moveStaged(Request $request): JsonResponse
    {
        $this->authorize('deployments.edit');

        $data = $request->validate([
            'item_ids' => 'required|array|min:1',
            'item_ids.*' => 'integer',
            'location_id' => 'required|integer|exists:locations,id',
        ]);

        $moved = $this->storage->moveStaged(
            DeploymentItem::with('wave')->whereIn('id', $data['item_ids'])->get(),
            (int) $data['location_id'],
        );

        return response()->json(Helper::formatStandardApiResponse('success', ['moved' => $moved],
            trans('admin/deployments/general.storage_staged_moved', ['count' => $moved])));
    }

    /** Add a location to the storage rooms, or take it off. */
    public function room(Request $request, Location $location): JsonResponse
    {
        $this->authorize('deployments.edit');

        $show = (bool) $request->validate(['show' => 'required|boolean'])['show'];
        $this->storage->showRoom($location->id, $show);

        return response()->json(Helper::formatStandardApiResponse('success', ['id' => $location->id, 'show_in_storage' => $show],
            trans('admin/deployments/general.'.($show ? 'storage_location_added' : 'storage_location_removed'))));
    }

    /**
     * Save the capacities and wave rooms. `rooms` is the whole list, so it
     * has to be sent even to clear it: a room left out loses its capacity.
     * Only the waves named change.
     */
    public function config(Request $request): JsonResponse
    {
        $this->authorize('view', Order::class);
        $this->authorize('deployments.edit');

        $data = $request->validate([
            'rooms' => 'present|array',
            'rooms.*.location_id' => 'required|integer|exists:locations,id',
            'rooms.*.capacity' => 'required|integer|min:0|max:100000',
            'waves' => 'sometimes|array',
            'waves.*' => 'nullable|integer|exists:locations,id',
        ]);

        $this->storage->saveConfig($data['rooms'], $data['waves'] ?? []);

        return response()->json(Helper::formatStandardApiResponse('success', null, trans('admin/deployments/general.storage_config_saved')));
    }

    private function assetJson(Asset $asset): array
    {
        return [
            'id' => $asset->id,
            'asset_tag' => $asset->asset_tag,
            'name' => $asset->name,
            'serial' => $asset->serial,
            'model' => $asset->model?->name,
            'status_id' => $asset->status_id,
            'location_id' => $asset->rtd_location_id,
        ];
    }

    private function stagedJson(DeploymentItem $item): array
    {
        return [
            'item_id' => $item->id,
            'asset' => $item->asset ? $this->assetJson($item->asset) : null,
            'model' => $item->asset?->model?->name ?: $item->model?->name,
            'stage' => $item->stageLabel(),
            'wave' => $item->wave ? ['id' => $item->wave->id, 'name' => $item->wave->name] : null,
            'order_number' => $item->orderItem?->order?->order_number,
            'location_id' => $item->storageLocationId(),
        ];
    }
}
