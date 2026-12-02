<?php

namespace App\Http\Controllers\Api;

use App\Helpers\Helper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\DisposalRunsController as WebDisposalRunsController;
use App\Models\Asset;
use App\Models\DisposalRun;
use App\Services\Deployments\DisposalRuns;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Recycling and donation pickups over the API: what is waiting, and
 * everything the pages can do with a run.
 */
class DisposalRunsController extends Controller
{
    public function __construct(private DisposalRuns $runs) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('deployments.view');

        $request->validate(['open' => 'sometimes|boolean']);
        $runs = DisposalRun::with(['assets.model', 'assets.status', 'assets.location', 'assets.defaultLoc'])
            ->when($request->boolean('open'), fn ($q) => $q->open())
            ->orderByDesc('id')
            ->limit(200)
            ->get();
        $waiting = $this->runs->waiting();

        return $this->success([
            'waiting_total' => $waiting->count(),
            'waiting' => $waiting->map(fn (array $row) => $this->assetJson($row['asset']) + [
                'kind' => $row['kind'],
                'run_id' => $row['run_id'],
                'checked_out' => $row['checked_out'],
            ])->all(),
            'runs' => $runs->map(fn (DisposalRun $run) => $this->json($run))->all(),
        ]);
    }

    public function show(DisposalRun $run): JsonResponse
    {
        $this->authorize('deployments.view');

        return $this->success($this->json($run));
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('deployments.edit');

        $data = $request->validate([
            'asset_ids' => 'required|array|min:1',
            'asset_ids.*' => 'integer',
        ] + DisposalRuns::detailRules());
        $result = $this->runs->start($data['asset_ids'], $data, $request->user(), $request->boolean('notify_receiving', true));

        if (! $result['run']) {
            return response()->json(Helper::formatStandardApiResponse('error', ['skipped' => $result['skipped']],
                trans('admin/deployments/general.disposal_none_added')));
        }

        return $this->success(['run' => $this->json($result['run']), 'skipped' => $result['skipped']]);
    }

    public function add(Request $request, DisposalRun $run): JsonResponse
    {
        $this->authorize('deployments.edit');

        $data = $request->validate(['asset_ids' => 'required|array|min:1', 'asset_ids.*' => 'integer']);

        return $this->attempt($run, fn () => $this->runs->add($run, $data['asset_ids']));
    }

    public function remove(DisposalRun $run, int $asset): JsonResponse
    {
        $this->authorize('deployments.edit');

        return $this->attempt($run, fn () => $this->runs->remove($run, $asset));
    }

    public function update(Request $request, DisposalRun $run): JsonResponse
    {
        $this->authorize('deployments.edit');

        $data = $request->validate(DisposalRuns::detailRules());

        return $this->attempt($run, fn () => $this->runs->update(
            $run, $data, $request->user(), $request->boolean('notify_receiving', true)));
    }

    public function pickedUp(Request $request, DisposalRun $run): JsonResponse
    {
        $this->authorize('deployments.edit');

        $request->validate(['picked_up_at' => 'required|date|before_or_equal:today']);

        return $this->attempt($run, fn () => $this->runs->pickedUp(
            $run, $request->date('picked_up_at')->toDateString(), $request->user()));
    }

    public function undoPickedUp(Request $request, DisposalRun $run): JsonResponse
    {
        $this->authorize('deployments.edit');

        return $this->attempt($run, fn () => $this->runs->undoPickedUp($run, $request->user()));
    }

    public function reopen(DisposalRun $run): JsonResponse
    {
        $this->authorize('deployments.edit');

        return $this->attempt($run, fn () => $this->runs->reopen($run));
    }

    public function cancel(DisposalRun $run): JsonResponse
    {
        $this->authorize('deployments.edit');

        return $this->attempt($run, fn () => $this->runs->cancel($run));
    }

    private function attempt(DisposalRun $run, callable $action): JsonResponse
    {
        try {
            $result = $action();
        } catch (InvalidArgumentException $e) {
            return response()->json(Helper::formatStandardApiResponse('error', null, $e->getMessage()));
        }

        return $this->success(['run' => $this->json($run->fresh())] + (is_array($result) ? $result : []));
    }

    /** @param  array<string, mixed>  $payload */
    private function success(array $payload): JsonResponse
    {
        return response()->json(Helper::formatStandardApiResponse('success', $payload, null));
    }

    private function json(DisposalRun $run): array
    {
        $run->loadMissing(['assets.model', 'assets.status', 'assets.location', 'assets.defaultLoc']);

        return [
            'id' => $run->id,
            'url' => route('disposal-runs.show', $run),
            'status' => $run->status,
            'collector' => $run->collector,
            'reference' => $run->reference,
            'scheduled_date' => $run->scheduled_date?->toDateString(),
            'scheduled_window' => $run->scheduled_window,
            'receiving_notified_at' => $run->receiving_notified_at?->toIso8601String(),
            'picked_up_at' => $run->picked_up_at?->toDateString(),
            'picked_up_by' => $run->picked_up_by,
            'notes' => $run->notes,
            'created_by' => $run->created_by,
            'assets' => $run->assets->map(fn (Asset $asset) => $this->assetJson($asset) + [
                'picked_up' => DisposalRun::wentOn($asset),
            ])->values()->all(),
        ];
    }

    private function assetJson(Asset $asset): array
    {
        return [
            'id' => $asset->id,
            'asset_tag' => $asset->asset_tag,
            'name' => $asset->name,
            'model' => $asset->model?->name,
            'serial' => $asset->serial,
            'status' => $asset->status?->name,
            'location' => WebDisposalRunsController::locationOf($asset),
            'decommission_date' => $asset->decommission_date,
        ];
    }
}
