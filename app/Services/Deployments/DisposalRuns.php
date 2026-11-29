<?php

namespace App\Services\Deployments;

use App\Models\Asset;
use App\Models\DisposalRun;
use App\Models\Statuslabel;
use App\Models\User;
use App\Services\Settings\Preferences;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Recycling and donation pickups. Both leave on the same run, so one run can
 * hold either. Marking it picked up puts each device on its own final status,
 * recycled or donated, with the day it left as its decommission date.
 */
class DisposalRuns
{
    /** The flows a run collects, and the preference naming each one's final status. */
    public const KINDS = [
        'recycling' => 'disposal.recycled_status',
        'donations' => 'disposal.donated_status',
    ];

    /** The details staff can set on a run. */
    private const DETAILS = ['collector', 'reference', 'scheduled_date', 'scheduled_window', 'notes'];

    public function __construct(private DecommissionLane $lane, private StorageInventory $storage) {}

    /** Validation for those details, shared by the page and the API. */
    public static function detailRules(): array
    {
        return [
            'collector' => 'sometimes|nullable|string|max:191',
            'reference' => 'sometimes|nullable|string|max:64',
            'scheduled_date' => 'sometimes|nullable|date',
            'scheduled_window' => 'sometimes|nullable|string|max:64',
            'notes' => 'sometimes|nullable|string|max:2000',
        ];
    }

    /**
     * Every device waiting to be recycled or donated, on a run or not.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function waiting(): Collection
    {
        $runs = $this->openRunByAsset();

        return Asset::query()
            ->whereIn('status_id', Preferences::statusIds('status.decommission_lane') ?: [-1])
            ->whereNull('decommission_date')
            ->with(['model', 'status', 'location', 'defaultLoc'])
            ->orderBy('asset_tag')
            ->get()
            ->toBase()
            ->filter(fn (Asset $asset) => $this->kind($asset) !== null)
            ->map(fn (Asset $asset) => $this->waitingRow($asset, $runs[$asset->id] ?? null))
            ->values();
    }

    /** @return array<string, mixed> */
    private function waitingRow(Asset $asset, ?int $runId): array
    {
        return [
            'asset' => $asset,
            'kind' => $this->kind($asset),
            'run_id' => $runId,
            'checked_out' => $asset->assigned_to !== null,
        ];
    }

    /**
     * Start a run. Devices that cannot go on it come back as skipped, and no
     * run is made when nothing can.
     *
     * @param  array<int, int|string>  $assetIds
     * @param  array<string, mixed>  $details
     * @return array{run: DisposalRun|null, added: int, skipped: array<string, string>}
     */
    public function start(array $assetIds, array $details, User $user): array
    {
        return DB::transaction(function () use ($assetIds, $details, $user) {
            [$eligible, $skipped] = $this->split($assetIds);
            if ($eligible->isEmpty()) {
                return ['run' => null, 'added' => 0, 'skipped' => $skipped];
            }

            $run = new DisposalRun(['created_by' => $user->id]);
            $this->fillDetails($run, $details)->save();
            $this->attach($run, $eligible);

            return ['run' => $run, 'added' => $eligible->count(), 'skipped' => $skipped];
        });
    }

    /**
     * @param  array<int, int|string>  $assetIds
     * @return array{added: int, skipped: array<string, string>}
     */
    public function add(DisposalRun $run, array $assetIds): array
    {
        return DB::transaction(function () use ($run, $assetIds) {
            $run = $this->lockOpen($run);
            [$eligible, $skipped] = $this->split($assetIds);
            $this->attach($run, $eligible);

            return ['added' => $eligible->count(), 'skipped' => $skipped];
        });
    }

    public function remove(DisposalRun $run, int $assetId): void
    {
        DB::transaction(function () use ($run, $assetId) {
            $run = $this->lockOpen($run);
            if ($run->assets()->detach($assetId)) {
                $this->storage->log($assetId, trans('admin/deployments/general.disposal_log_removed', ['id' => $run->id]));
            }
        });
    }

    /** @param  array<string, mixed>  $details */
    public function update(DisposalRun $run, array $details): DisposalRun
    {
        return DB::transaction(function () use ($run, $details) {
            $run = $this->fillDetails($this->lockOpen($run), $details);
            $run->save();

            return $run;
        });
    }

    public function cancel(DisposalRun $run): void
    {
        DB::transaction(fn () => $this->lockOpen($run)->update(['status' => 'cancelled']));
    }

    /**
     * It left. A device still waiting gets its final status and the date; one
     * already given that status by hand only needs the date. Anything pulled
     * out since, or checked out, did not go: it is left alone and recorded
     * as staying. If nothing went, the run stays open.
     *
     * @return array{picked_up: int, left: array<int, string>}
     */
    public function pickedUp(DisposalRun $run, string $date, User $user): array
    {
        return DB::transaction(function () use ($run, $date, $user) {
            $run = $this->lockOpen($run);
            $final = array_map(fn (string $preference) => $this->finalStatus($preference), self::KINDS);
            $assets = Asset::query()
                ->whereIn('id', $run->assets()->pluck('assets.id'))
                ->with('status')
                ->orderBy('asset_tag')
                ->lockForUpdate()
                ->get();

            $went = [];
            $left = [];
            foreach ($run->assets()->whereNotIn('assets.id', $assets->pluck('id'))->get() as $gone) {
                $left[$gone->id] = (string) $gone->asset_tag;
            }

            foreach ($assets as $asset) {
                $kind = $this->kind($asset);
                $markedByHand = $kind === null
                    && in_array((int) $asset->status_id, array_map(fn ($status) => (int) $status?->id, $final), true);
                if ($asset->assigned_to !== null || $asset->decommission_date || ($kind === null && ! $markedByHand)) {
                    $left[$asset->id] = (string) $asset->asset_tag;

                    continue;
                }

                if ($kind !== null) {
                    if (! $final[$kind]) {
                        throw new InvalidArgumentException(trans('admin/deployments/general.disposal_no_final_status', [
                            'status' => implode(', ', Preferences::statusNames(self::KINDS[$kind])),
                        ]));
                    }
                    $asset->status_id = $final[$kind]->id;
                }

                $asset->decommission_date = $date;
                if (! $asset->save()) {
                    throw new InvalidArgumentException($asset->asset_tag.': '.$asset->getErrors()->first());
                }
                $this->storage->log($asset->id, trans('admin/deployments/general.disposal_log_picked_up', ['id' => $run->id]));
                $went[] = $asset->id;
            }

            if ($went === []) {
                throw new InvalidArgumentException(trans('admin/deployments/general.disposal_nothing_to_pick_up'));
            }

            DB::table('disposal_run_assets')->where('disposal_run_id', $run->id)
                ->update(['picked_up' => false, 'updated_at' => now()]);
            DB::table('disposal_run_assets')->where('disposal_run_id', $run->id)
                ->whereIn('asset_id', $went)->update(['picked_up' => true]);
            $run->update(['status' => 'picked_up', 'picked_up_at' => $date, 'picked_up_by' => $user->id]);

            return ['picked_up' => count($went), 'left' => array_values($left)];
        });
    }

    /** "recycling", "donations", or null when it is waiting for neither. */
    public function kind(Asset $asset): ?string
    {
        $name = $asset->status?->name;
        if (! Preferences::statusMatches('status.decommission_lane', $name)) {
            return null;
        }

        $kind = $this->lane->kindOf((string) $name)['key'];

        return array_key_exists($kind, self::KINDS) ? $kind : null;
    }

    /** @return array<int, int> asset id => open run id */
    private function openRunByAsset(): array
    {
        return DB::table('disposal_run_assets')
            ->join('disposal_runs', 'disposal_runs.id', '=', 'disposal_run_assets.disposal_run_id')
            ->whereIn('disposal_runs.status', DisposalRun::OPEN_STATUSES)
            ->pluck('disposal_run_assets.disposal_run_id', 'disposal_run_assets.asset_id')
            ->all();
    }

    /**
     * The devices that can go on a run, and why the others cannot. Rows are
     * locked first, so one device never lands on two runs at once.
     *
     * @param  array<int, int|string>  $assetIds
     * @return array{0: Collection<int, Asset>, 1: array<string, string>}
     */
    private function split(array $assetIds): array
    {
        $assets = Asset::query()->whereIn('id', $assetIds)->with('status')
            ->orderBy('id')->lockForUpdate()->get()->toBase();
        $runs = $this->openRunByAsset();
        $skipped = [];

        $eligible = $assets->filter(function (Asset $asset) use ($runs, &$skipped) {
            $reason = match (true) {
                $this->kind($asset) === null || (bool) $asset->decommission_date => 'disposal_skip_not_waiting',
                $asset->assigned_to !== null => 'disposal_skip_checked_out',
                isset($runs[$asset->id]) => 'disposal_skip_on_run',
                default => null,
            };
            if ($reason) {
                $skipped[$asset->asset_tag ?: '#'.$asset->id] = trans('admin/deployments/general.'.$reason);
            }

            return $reason === null;
        })->values();

        return [$eligible, $skipped];
    }

    /** @param  Collection<int, Asset>  $assets */
    private function attach(DisposalRun $run, Collection $assets): void
    {
        $run->assets()->attach($assets->pluck('id')->all());
        foreach ($assets as $asset) {
            $this->storage->log($asset->id, trans('admin/deployments/general.disposal_log_added', ['id' => $run->id]));
        }
    }

    /** @param  array<string, mixed>  $details */
    private function fillDetails(DisposalRun $run, array $details): DisposalRun
    {
        $run->fill(array_intersect_key($details, array_flip(self::DETAILS)));
        $run->status = $run->scheduled_date ? 'scheduled' : 'open';

        return $run;
    }

    private function lockOpen(DisposalRun $run): DisposalRun
    {
        $locked = DisposalRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
        if (! $locked->isOpen()) {
            throw new InvalidArgumentException(trans('admin/deployments/general.disposal_not_open'));
        }

        return $locked;
    }

    private function finalStatus(string $preference): ?Statuslabel
    {
        return Statuslabel::whereIn('id', Preferences::statusIds($preference) ?: [-1])
            ->where('archived', 1)
            ->first();
    }
}
