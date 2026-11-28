<?php

namespace App\Services\Deployments;

use App\Models\Actionlog;
use App\Models\Asset;
use App\Models\DeploymentItem;
use App\Models\Location;
use App\Services\AssetChangeNotifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What is in storage, and moving it. Every move leaves an entry in the
 * device's history naming the old room, the new one and who moved it.
 */
class StorageInventory
{
    /**
     * Wave devices physically on hand, including those with no room yet.
     *
     * @return Collection<int, DeploymentItem>
     */
    public function stagedItems(): Collection
    {
        return DeploymentItem::query()
            ->with(['stage', 'wave', 'asset.model', 'model.refreshCatalogItem', 'orderItem.order'])
            ->inStorage()
            ->get();
    }

    /**
     * The shelf itself: deployable-status devices checked out to nobody and
     * nothing. A device a wave is still moving is not shelf stock — it is
     * either staged or not physically here at all.
     *
     * @return Collection<int, Asset>
     */
    public function shelfAssets(): Collection
    {
        $transiting = DeploymentItem::query()
            ->whereNull('deployed_at')
            ->whereNotNull('asset_id')
            ->pluck('asset_id')
            ->merge(DeploymentItem::query()
                ->whereNull('deployed_at')
                ->whereNotNull('replaces_asset_id')
                ->pluck('replaces_asset_id'))
            ->unique()
            ->all();

        return Asset::query()
            ->whereNull('assigned_to')
            ->whereHas('status', fn ($q) => $q->where('deployable', 1))
            ->when($transiting !== [], fn ($q) => $q->whereNotIn('id', $transiting))
            ->with(['model', 'location', 'defaultLoc'])
            ->orderBy('asset_tag')
            ->get();
    }

    /** Move a shelf device: its home and its current location both follow. */
    public function moveAsset(Asset $asset, int $locationId): void
    {
        $values = ['rtd_location_id' => $locationId, 'location_id' => $locationId];
        $changed = [];
        foreach ($values as $column => $new) {
            if ((int) $asset->{$column} !== $new) {
                $changed[$column] = ['old' => $asset->{$column}, 'new' => $new];
            }
        }
        if ($changed === []) {
            return;
        }

        DB::transaction(function () use ($asset, $values, $changed) {
            Asset::whereKey($asset->id)->update($values);
            $this->log($asset->id, trans('admin/deployments/general.storage_log_moved'), $changed);
        });
        AssetChangeNotifier::announceMany([$asset->id], 'storage move', array_keys($changed));
    }

    /**
     * Put wave devices in a room. The room is recorded on the wave row, not
     * the asset, so the history entry says it in words.
     *
     * @param  iterable<int, DeploymentItem>  $items
     */
    public function moveStaged(iterable $items, int $locationId): int
    {
        $names = Location::withTrashed()->pluck('name', 'id');
        $moved = 0;

        DB::transaction(function () use ($items, $locationId, $names, &$moved) {
            foreach ($items as $item) {
                $from = $item->storageLocationId();
                DeploymentItem::whereKey($item->id)->update(['storage_location_id' => $locationId]);
                $moved++;

                if ($item->asset_id && (int) $from !== $locationId) {
                    $this->log($item->asset_id, trans('admin/deployments/general.storage_log_staged', [
                        'from' => $names->get($from) ?: trans('admin/deployments/general.storage_log_no_room'),
                        'to' => $names->get($locationId),
                    ]));
                }
            }
        });

        return $moved;
    }

    /** @param  array<string, array{old: mixed, new: mixed}>  $changed */
    public function log(int $assetId, string $note, array $changed = []): void
    {
        $log = new Actionlog;
        $log->forceFill([
            'item_type' => Asset::class,
            'item_id' => $assetId,
            'created_by' => auth()->id(),
            'action_date' => now(),
            'note' => $note,
            'log_meta' => $changed === [] ? null : json_encode($changed),
        ]);
        $log->logaction('update');
    }
}
