<?php

namespace App\Services\Deployments;

use App\Models\Actionlog;
use App\Models\Asset;
use App\Models\DeploymentItem;
use App\Models\DeploymentWave;
use App\Models\Location;
use App\Services\ArrivalAllocator;
use App\Services\AssetChangeNotifier;
use App\Services\Settings\Preferences;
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
     * The shelf itself: devices checked out to nobody and nothing, either in
     * a deployable status or an arrival not allocated to anyone. A deployable
     * device a wave is still moving is not shelf stock — it is either staged
     * or not physically here at all. An arrival is here whatever its wave
     * says, so only one already staged is left out. Missing devices are
     * never in storage.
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
        $arrivals = app(ArrivalAllocator::class)->unallocatedArrivals()->pluck('id')
            ->diff(DeploymentItem::query()->inStorage()->whereNotNull('asset_id')->pluck('asset_id'))
            ->all();

        return Asset::query()
            ->whereNull('assigned_to')
            ->whereNotIn('status_id', Preferences::statusIds('status.missing'))
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q
                    ->whereHas('status', fn ($q) => $q->where('deployable', 1))
                    ->whereNotIn('id', $transiting))
                ->orWhereIn('id', $arrivals))
            ->with(['model', 'location', 'defaultLoc'])
            ->orderBy('asset_tag')
            ->get();
    }

    /**
     * The whole storage picture, as the page and the API both show it.
     *
     * @return array<string, Collection>
     */
    public function overview(): array
    {
        // Grouped by where the device is actually staged: its own location, or
        // failing that its wave's. Configuring the wave is the normal act, so
        // items inherit from it rather than each needing to be set by hand.
        // Zero holds the devices no room has claimed.
        $staged = $this->stagedItems()->toBase()->groupBy(fn (DeploymentItem $item) => $item->storageLocationId() ?: 0);
        $shelf = $this->shelfAssets()->toBase()->groupBy(fn (Asset $asset) => $asset->rtd_location_id ?: 0);
        $stagedRooms = $staged->keys()->filter()->all();

        return [
            'staged' => $staged,
            'shelf' => $shelf,
            // One set of rooms: flagged storage rooms, rooms holding shelf
            // stock, rooms with a declared capacity, and rooms where wave
            // devices are physically staged.
            'rooms' => Location::query()
                ->where(fn ($q) => $q->where('show_in_storage', true)
                    ->orWhereNotNull('storage_capacity')
                    ->orWhereIn('id', $shelf->keys()->filter()->merge($stagedRooms)->all()))
                ->orderBy('name')
                ->get(),
            // Every room that either declares a capacity or holds a staged
            // device, so one staged into an uncapped room can be configured.
            'configRooms' => Location::query()
                ->where(fn ($q) => $q->whereNotNull('storage_capacity')->orWhereIn('id', $stagedRooms))
                ->orderBy('name')
                ->get(),
            'configWaves' => DeploymentWave::query()
                ->where(fn ($q) => $q->whereNull('wave_state')->orWhere('wave_state', '!=', 'done'))
                ->ordered()
                ->get(),
        ];
    }

    /** Add a location to the storage rooms, or take it off. Its devices stay put. */
    public function showRoom(int $locationId, bool $show): void
    {
        Location::whereKey($locationId)->update(['show_in_storage' => $show]);
    }

    /**
     * Save which rooms have a capacity and the room each wave stages in. The
     * rooms given are the whole list: one left out loses its capacity.
     *
     * @param  array<int, array<string, mixed>>  $rooms
     * @param  array<int|string, int|string|null>  $waves
     */
    public function saveConfig(array $rooms, array $waves): void
    {
        // Last row wins if somebody picks the same room twice — one capacity
        // per room is the only thing the column can mean.
        $capacities = collect($rooms)
            ->filter(fn ($row) => filled($row['location_id'] ?? null) && filled($row['capacity'] ?? null))
            ->mapWithKeys(fn ($row) => [(int) $row['location_id'] => (int) $row['capacity']]);

        DB::transaction(function () use ($capacities, $waves) {
            Location::whereNotNull('storage_capacity')
                ->whereNotIn('id', $capacities->keys()->all() ?: [0])
                ->update(['storage_capacity' => null]);

            foreach ($capacities as $locationId => $capacity) {
                Location::whereKey($locationId)->update(['storage_capacity' => $capacity]);
            }

            foreach ($waves as $waveId => $locationId) {
                DeploymentWave::whereKey((int) $waveId)->update(['storage_location_id' => $locationId ?: null]);
            }
        });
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
