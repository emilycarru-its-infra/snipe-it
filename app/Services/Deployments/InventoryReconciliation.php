<?php

namespace App\Services\Deployments;

use App\Models\Asset;
use App\Models\DeploymentItem;
use App\Models\InventoryCheck;
use App\Models\Location;
use App\Models\Statuslabel;
use App\Models\User;
use App\Services\Settings\Preferences;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Physical inventory reconciliation.
 *
 * A round is live: it lists what the storage page shows now. A device that
 * arrives in storage while the newest round is open joins it, and an open
 * check whose device has left storage (checked out, or gone to a wave) drops
 * off the list until the device comes back. A finished check stays finished.
 * A
 * storage check is done only when both its location and its status have been
 * reviewed in person and match the record. A value that changes before the
 * other half is confirmed has to be looked at again. A missing device has no
 * location, so its status alone finishes it and its location is cleared.
 *
 * Display checks come from the display sync, which reports monitors only a
 * look at the desk can identify. Either answer ends with an asset carrying
 * the serial the monitor reports, so that is what completes one. A check
 * missing from a later report stays pending: the computer may just be off.
 *
 * Every confirmation can be undone on its own. The check keeps the record as
 * it stood before and after each one, and undo puts back what that step
 * changed, but only while nothing else has changed it since.
 */
class InventoryReconciliation
{
    public function __construct(private StorageInventory $storage) {}

    /**
     * Add every device now in storage to the round. Running it again for the
     * same round adds only devices that are not in it yet.
     */
    public function start(string $round): int
    {
        return $this->add($round, $this->inStorageIds());
    }

    /**
     * The ids of every device the storage page shows now.
     *
     * @return Collection<int, int>
     */
    public function inStorageIds(): Collection
    {
        return $this->storage->stagedItems()->pluck('asset_id')
            ->merge($this->storage->shelfAssets()->pluck('id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
    }

    /** @param  Collection<int, int>  $ids */
    private function add(string $round, Collection $ids): int
    {
        return $ids->filter(fn ($id) => InventoryCheck::firstOrCreate(
            ['round' => $round, 'asset_id' => $id],
            ['kind' => InventoryCheck::STORAGE],
        )->wasRecentlyCreated)->count();
    }

    /** @return Collection<int, string> Round names, newest first. */
    public function rounds(): Collection
    {
        return InventoryCheck::query()
            ->where('kind', InventoryCheck::STORAGE)
            ->groupBy('round')
            ->orderByRaw('MIN(id) DESC')
            ->pluck('round');
    }

    /**
     * Checks for the page and the API, with how many are pending and done
     * under the same kind and round. Display checks belong to no round, so
     * they show beside any of them.
     *
     * @return array{rows: Collection<int, array<string, mixed>>, pending: int, done: int}
     */
    public function listing(string $state, string $kind, ?string $round): array
    {
        $inStorage = $this->inStorageIds();
        // Devices that reached storage after the newest round started join it.
        if ($round !== null && $round === $this->rounds()->first()) {
            $this->add($round, $inStorage);
        }

        $base = InventoryCheck::query()
            ->where(fn ($q) => $q->where('kind', InventoryCheck::DISPLAY)
                ->orWhere(fn ($q) => $q->where('kind', InventoryCheck::STORAGE)->where('round', $round)))
            ->when(in_array($kind, InventoryCheck::KINDS, true), fn ($q) => $q->where('kind', $kind));
        // An open storage check counts only while its device is in storage.
        $pending = fn ($q) => $q->pending()->where(fn ($q) => $q->where('kind', InventoryCheck::DISPLAY)
            ->orWhereIn('asset_id', $inStorage));
        $all = fn ($q) => $q->where(fn ($q) => $q->whereNotNull('completed_at')
            ->orWhere('kind', InventoryCheck::DISPLAY)
            ->orWhereIn('asset_id', $inStorage));

        $checks = (clone $base)
            ->when($state === 'pending', $pending)
            ->when($state === 'done', fn ($q) => $q->done())
            ->when($state === 'all', $all)
            ->with(['asset.model', 'locationConfirmer', 'statusConfirmer', 'completer'])
            ->get();

        return [
            'rows' => $this->present($checks),
            'pending' => $pending(clone $base)->count(),
            'done' => (clone $base)->done()->count(),
        ];
    }

    /**
     * @param  Collection<int, InventoryCheck>  $checks
     * @return Collection<int, array<string, mixed>>
     */
    public function present(Collection $checks): Collection
    {
        $staged = $this->stagedByAsset($checks->pluck('asset_id'));
        $locations = Location::withTrashed()->pluck('name', 'id');
        $statuses = Statuslabel::withTrashed()->pluck('name', 'id');
        $held = Asset::query()
            ->whereIn('id', $checks->flatMap(fn (InventoryCheck $check) => $check->details['held_asset_ids'] ?? [])->unique())
            ->get(['id', 'asset_tag', 'serial', 'assigned_to'])
            ->keyBy('id');

        return $checks
            ->map(fn (InventoryCheck $check): array => $this->presentOne($check, $staged, $locations, $statuses, $held))
            ->sortBy(fn (array $row) => [
                $row['check']->kind === InventoryCheck::DISPLAY ? 1 : 0,
                $row['fields']['location']['name'] ?? '',
                $row['asset']->asset_tag ?? $row['check']->serial ?? '',
            ])->values();
    }

    /**
     * @param  Collection<int, DeploymentItem>  $staged
     * @param  Collection<int, string>  $locations
     * @param  Collection<int, string>  $statuses
     * @param  Collection<int, Asset>  $held
     * @return array<string, mixed>
     */
    private function presentOne(InventoryCheck $check, Collection $staged, Collection $locations, Collection $statuses, Collection $held): array
    {
        $asset = $check->asset;
        $row = ['check' => $check, 'asset' => $asset, 'fields' => [], 'held' => collect(), 'undoable' => $this->undoable($check)];

        if ($check->kind === InventoryCheck::DISPLAY) {
            $row['held'] = collect($check->details['held_asset_ids'] ?? [])
                ->map(fn ($id) => $held->get($id))->filter()->values();

            return $row;
        }

        $current = [
            'location' => $asset ? $this->currentLocationId($asset, $staged->get($asset->id)) : null,
            'status' => $asset ? (int) $asset->status_id : null,
        ];
        foreach ($current as $field => $id) {
            $recorded = $check->{$field.'_confirmed_at'} ? $check->{$field.'_id'} : null;
            // A finished check keeps what was confirmed; an open one is
            // only confirmed while the record still agrees.
            $confirmed = $recorded !== null && ($check->isDone() || $recorded === $id);
            $shown = $confirmed || $check->isDone() ? $recorded : $id;
            $name = $field === 'location' ? $locations->get($shown) : $statuses->get($shown);
            $row['fields'][$field] = [
                'id' => $shown,
                'name' => $name,
                'label' => $field === 'location' ? $this->roomCode($name) : $name,
                'confirmed' => $confirmed,
                'by' => $confirmed ? $check->{$field.'Confirmer'}?->display_name : null,
                'at' => $confirmed ? $check->{$field.'_confirmed_at'} : null,
            ];
        }

        return $row;
    }

    /** "B1120 - Storage" is "B1120". A name with no room code stays whole. */
    private function roomCode(?string $name): ?string
    {
        return preg_match('/^[A-Z]\d{4}/', (string) $name, $code) ? $code[0] : $name;
    }

    /**
     * The wave rows holding these devices in storage, by asset id.
     *
     * @param  iterable<int, int|null>  $assetIds
     * @return Collection<int, DeploymentItem>
     */
    public function stagedByAsset(iterable $assetIds): Collection
    {
        return DeploymentItem::query()
            ->with('wave')
            ->inStorage()
            ->whereIn('asset_id', collect($assetIds)->filter()->unique()->values())
            ->orderByDesc('id')
            ->get()
            ->keyBy('asset_id');
    }

    /**
     * Where the record says the device is: its staging room, or its own
     * location. A device on the shelf is in its storage room, or failing
     * that wherever it was last put.
     */
    public function currentLocationId(Asset $asset, ?DeploymentItem $staged): ?int
    {
        $id = $staged
            ? $staged->storageLocationId()
            : ($asset->assigned_to
                ? ($asset->location_id ?: $asset->rtd_location_id)
                : ($asset->rtd_location_id ?: $asset->location_id));

        return $id ? (int) $id : null;
    }

    /**
     * Confirm the location or the status, correcting the record first when
     * the device was found with something else. `$expected` is the value the
     * person was looking at; if the record has moved on, nothing is written.
     */
    public function confirm(InventoryCheck $check, string $field, int $value, ?int $expected, User $user): InventoryCheck
    {
        return DB::transaction(function () use ($check, $field, $value, $expected, $user) {
            $check = InventoryCheck::whereKey($check->id)->lockForUpdate()->firstOrFail();
            $asset = Asset::whereKey($check->asset_id)->lockForUpdate()->first();

            if ($check->kind !== InventoryCheck::STORAGE || $check->isDone() || ! $asset) {
                throw new InvalidArgumentException(trans('admin/deployments/general.recon_not_open'));
            }
            if (! $this->inStorageIds()->contains($asset->id)) {
                throw new InvalidArgumentException(trans('admin/deployments/general.recon_left_storage'));
            }

            $staged = $this->stagedByAsset([$asset->id])->get($asset->id);
            $current = $field === 'location'
                ? $this->currentLocationId($asset, $staged)
                : (int) $asset->status_id;

            if ($current !== $expected) {
                throw new InvalidArgumentException(trans('admin/deployments/general.recon_stale'));
            }

            $before = $this->snapshot($asset);
            if ($field === 'status' && $this->isMissing($value)) {
                $this->markMissing($asset, $value, $user);
            } elseif ($value !== $current) {
                $field === 'location'
                    ? $this->correctLocation($asset, $staged, $value)
                    : $this->correctStatus($asset, $value, $user);
            }

            $check->fill([
                $field.'_id' => $value,
                $field.'_confirmed_at' => now(),
                $field.'_confirmed_by' => $user->id,
            ]);
            $this->settle($check, $asset->refresh(), $user);
            $undo = $check->undo ?? [];
            $undo[$field] = ['before' => $before, 'after' => $this->snapshot($asset), 'by' => $user->id, 'at' => now()->toIso8601String()];
            // A confirmation the step above cleared has nothing left to undo.
            foreach (['location', 'status'] as $other) {
                if (! $check->{$other.'_confirmed_at'}) {
                    unset($undo[$other]);
                }
            }
            $check->undo = $undo;
            $check->save();

            $this->storage->log($asset->id, trans('admin/deployments/general.recon_log_'.$field, [
                'round' => $check->round,
                'value' => $field === 'location' ? Location::find($value)?->name : Statuslabel::find($value)?->name,
            ]));

            return $check;
        });
    }

    /** Send a check back to be looked at again. Undo puts back any change it made. */
    public function reopen(InventoryCheck $check): void
    {
        $check->update([
            'location_id' => null, 'location_confirmed_at' => null, 'location_confirmed_by' => null,
            'status_id' => null, 'status_confirmed_at' => null, 'status_confirmed_by' => null,
            'completed_at' => null, 'completed_by' => null, 'undo' => null,
        ]);
    }

    /** The steps on this check that undo can take back: location, status, display. */
    public function undoable(InventoryCheck $check): array
    {
        if ($check->kind === InventoryCheck::DISPLAY) {
            $closed = $check->isDone() && filled($check->notes) && ! isset($check->undo['display']);

            return isset($check->undo['display']) || $closed ? ['display'] : [];
        }

        return array_values(array_filter(['location', 'status'],
            fn (string $field) => $check->{$field.'_confirmed_at'} && isset($check->undo[$field])));
    }

    /**
     * Take back one step. For a storage check, the location or status
     * confirmation: anything it changed on the device is put back and the
     * check is open again. For a display check, the serial a same-monitor
     * answer gave is put back, or a note that closed it is reopened. Refused
     * when the record has changed since, so a later edit is never lost.
     */
    public function undo(InventoryCheck $check, string $field, User $user): InventoryCheck
    {
        return DB::transaction(function () use ($check, $field, $user) {
            $check = InventoryCheck::whereKey($check->id)->lockForUpdate()->firstOrFail();
            if (! in_array($field, $this->undoable($check), true)) {
                throw new InvalidArgumentException(trans('admin/deployments/general.recon_nothing_to_undo'));
            }

            if ($field === 'display') {
                $this->undoDisplay($check, $user);

                return $check;
            }

            $asset = Asset::whereKey($check->asset_id)->lockForUpdate()->first();
            if (! $asset) {
                throw new InvalidArgumentException(trans('admin/deployments/general.recon_not_open'));
            }

            ['before' => $before, 'after' => $after] = $check->undo[$field];
            $now = $this->snapshot($asset);
            $changed = [];
            foreach (['rtd_location_id', 'location_id', 'status_id'] as $column) {
                if (($before[$column] ?? null) !== ($after[$column] ?? null)) {
                    $changed[$column] = $before[$column] ?? null;
                    if (($now[$column] ?? null) !== ($after[$column] ?? null)) {
                        throw new InvalidArgumentException(trans('admin/deployments/general.recon_undo_stale'));
                    }
                }
            }
            $rooms = [];
            foreach ($after['staged'] ?? [] as $itemId => $room) {
                if (($before['staged'][$itemId] ?? null) !== $room) {
                    if (! array_key_exists($itemId, $now['staged']) || $now['staged'][$itemId] !== $room) {
                        throw new InvalidArgumentException(trans('admin/deployments/general.recon_undo_stale'));
                    }
                    $rooms[$itemId] = $before['staged'][$itemId] ?? null;
                }
            }

            if ($changed) {
                if ($user->cannot('update', $asset)) {
                    throw new InvalidArgumentException(trans('admin/deployments/general.recon_edit_denied'));
                }
                $asset->forceFill($changed);
                if (! $asset->save()) {
                    throw new InvalidArgumentException((string) $asset->getErrors()->first());
                }
            }
            $names = Location::withTrashed()->pluck('name', 'id');
            foreach ($rooms as $itemId => $room) {
                DeploymentItem::whereKey((int) $itemId)->update(['storage_location_id' => $room]);
                $this->storage->log($asset->id, trans('admin/deployments/general.storage_log_staged', [
                    'from' => $names->get($after['staged'][$itemId] ?? null) ?: trans('admin/deployments/general.storage_log_no_room'),
                    'to' => $names->get($room) ?: trans('admin/deployments/general.storage_log_no_room'),
                ]));
            }

            $undo = $check->undo;
            unset($undo[$field]);
            $check->fill([
                $field.'_id' => null, $field.'_confirmed_at' => null, $field.'_confirmed_by' => null,
                'completed_at' => null, 'completed_by' => null, 'undo' => $undo ?: null,
            ])->save();

            $this->storage->log($asset->id, trans('admin/deployments/general.recon_log_undo_'.$field, ['round' => $check->round]));

            return $check;
        });
    }

    private function undoDisplay(InventoryCheck $check, User $user): void
    {
        $entry = $check->undo['display'] ?? null;
        if ($entry) {
            $asset = Asset::whereKey($entry['asset_id'])->lockForUpdate()->first();
            if (! $asset || $this->serialKey((string) $asset->serial) !== $this->serialKey((string) $entry['after'])) {
                throw new InvalidArgumentException(trans('admin/deployments/general.recon_undo_stale'));
            }
            if ($user->cannot('update', $asset)) {
                throw new InvalidArgumentException(trans('admin/deployments/general.recon_edit_denied'));
            }
            $asset->serial = $entry['before'];
            if (! $asset->save()) {
                throw new InvalidArgumentException((string) $asset->getErrors()->first());
            }
        }

        $check->fill(['asset_id' => null, 'completed_at' => null, 'completed_by' => null, 'undo' => null])->save();
    }

    /**
     * What a step can change on a device: where it is, its home, its status,
     * and the room each of its open wave rows stages it in.
     *
     * @return array{rtd_location_id: int|null, location_id: int|null, status_id: int|null, staged: array<string, int|null>}
     */
    private function snapshot(Asset $asset): array
    {
        $id = fn ($value) => $value ? (int) $value : null;

        return [
            'rtd_location_id' => $id($asset->rtd_location_id),
            'location_id' => $id($asset->location_id),
            'status_id' => $id($asset->status_id),
            'staged' => DeploymentItem::query()
                ->where('asset_id', $asset->id)
                ->whereNull('deployed_at')
                ->orderBy('id')
                ->pluck('storage_location_id', 'id')
                ->mapWithKeys(fn ($room, $itemId) => [(string) $itemId => $id($room)])
                ->all(),
        ];
    }

    private function correctLocation(Asset $asset, ?DeploymentItem $staged, int $locationId): void
    {
        if ($asset->assigned_to) {
            throw new InvalidArgumentException(trans('admin/deployments/general.storage_move_assigned'));
        }

        if ($staged) {
            $this->storage->moveStaged([$staged], $locationId);
        } else {
            $this->storage->moveAsset($asset, $locationId);
        }
    }

    private function correctStatus(Asset $asset, int $statusId, User $user): void
    {
        if ($user->cannot('update', $asset)) {
            throw new InvalidArgumentException(trans('admin/deployments/general.recon_edit_denied'));
        }

        $asset->status_id = $statusId;
        if (! $asset->save()) {
            throw new InvalidArgumentException((string) $asset->getErrors()->first());
        }
    }

    private function isMissing(int $statusId): bool
    {
        return in_array($statusId, Preferences::statusIds('status.missing'), true);
    }

    /**
     * Nobody can find it, so it has no location: its own, and any staging
     * room. Saved together with the status, so the asset's history keeps
     * the location it had.
     */
    private function markMissing(Asset $asset, int $statusId, User $user): void
    {
        if ($asset->assigned_to) {
            throw new InvalidArgumentException(trans('admin/deployments/general.recon_missing_assigned'));
        }

        $asset->rtd_location_id = null;
        $asset->location_id = null;
        $this->correctStatus($asset, $statusId, $user);

        DeploymentItem::query()
            ->where('asset_id', $asset->id)
            ->whereNull('deployed_at')
            ->update(['storage_location_id' => null]);
    }

    /** Done is both halves confirmed and still matching the record, or missing. */
    private function settle(InventoryCheck $check, Asset $asset, User $user): void
    {
        $current = [
            'location' => $this->currentLocationId($asset, $this->stagedByAsset([$asset->id])->get($asset->id)),
            'status' => (int) $asset->status_id,
        ];

        foreach ($current as $field => $value) {
            if ($check->{$field.'_confirmed_at'} && (int) $check->{$field.'_id'} !== (int) $value) {
                $check->fill([$field.'_id' => null, $field.'_confirmed_at' => null, $field.'_confirmed_by' => null]);
            }
        }

        $missing = $this->isMissing($current['status']);
        if ($check->status_confirmed_at && ($check->location_confirmed_at || $missing)) {
            $check->fill(['completed_at' => now(), 'completed_by' => $user->id]);
        }
    }

    /**
     * Take the display sync's current list of monitors to check. Reported
     * again means the record still disagrees, so a closed one reopens.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function reportDisplays(array $rows): void
    {
        foreach ($rows as $row) {
            InventoryCheck::updateOrCreate(['serial' => $this->serialKey($row['serial'])], [
                'kind' => InventoryCheck::DISPLAY,
                'details' => [
                    'name' => $row['name'] ?? null,
                    'host_name' => $row['host_name'] ?? null,
                    'host_serial' => $row['host_serial'] ?? null,
                    'reason' => $row['reason'] ?? null,
                    'held_asset_ids' => array_map('intval', array_values($row['held_asset_ids'] ?? [])),
                ],
                'last_reported_at' => now(),
                'asset_id' => null,
                'undo' => null,
                'completed_at' => null,
                'completed_by' => null,
            ]);
        }

        $this->settleDisplays();
    }

    /** Complete display checks whose reported serial is now on an asset. */
    public function settleDisplays(?string $serial = null): void
    {
        $checks = InventoryCheck::query()
            ->where('kind', InventoryCheck::DISPLAY)
            ->pending()
            ->when($serial !== null, fn ($q) => $q->where('serial', $this->serialKey($serial)))
            ->get();

        if ($checks->isEmpty()) {
            return;
        }

        $assets = Asset::query()
            ->whereIn('serial', $checks->pluck('serial'))
            ->get(['id', 'serial'])
            ->keyBy(fn (Asset $asset) => $this->serialKey($asset->serial));

        foreach ($checks as $check) {
            if ($asset = $assets->get($check->serial)) {
                $check->update([
                    'asset_id' => $asset->id,
                    'completed_at' => now(),
                    'completed_by' => auth()->id(),
                ]);
            }
        }
    }

    /** The listed asset is this monitor, so it takes the serial the monitor reports. */
    public function sameDisplay(InventoryCheck $check, int $assetId, User $user): void
    {
        $this->assertOpenDisplay($check);
        if (! in_array($assetId, $check->details['held_asset_ids'] ?? [], true)) {
            throw new InvalidArgumentException(trans('admin/deployments/general.recon_not_listed'));
        }

        $asset = Asset::findOrFail($assetId);
        if ($user->cannot('update', $asset)) {
            throw new InvalidArgumentException(trans('admin/deployments/general.recon_edit_denied'));
        }

        // The asset observer completes the check once the serial is saved.
        $previous = $asset->serial;
        $asset->serial = $check->serial;
        if (! $asset->save()) {
            throw new InvalidArgumentException((string) $asset->getErrors()->first());
        }

        $check->refresh();
        $check->undo = ['display' => ['asset_id' => $asset->id, 'before' => $previous, 'after' => $asset->serial]];
        $check->save();
    }

    /** Close a display check no serial change can settle, saying what was found. */
    public function closeDisplay(InventoryCheck $check, string $notes, User $user): void
    {
        $this->assertOpenDisplay($check);
        $check->update(['notes' => $notes, 'completed_at' => now(), 'completed_by' => $user->id, 'undo' => null]);
    }

    private function assertOpenDisplay(InventoryCheck $check): void
    {
        if ($check->kind !== InventoryCheck::DISPLAY || $check->isDone()) {
            throw new InvalidArgumentException(trans('admin/deployments/general.recon_not_open'));
        }
    }

    private function serialKey(string $serial): string
    {
        return mb_strtoupper(trim($serial));
    }
}
