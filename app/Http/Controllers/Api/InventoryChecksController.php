<?php

namespace App\Http\Controllers\Api;

use App\Helpers\Helper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\InventoryChecksController as WebInventoryChecksController;
use App\Models\InventoryCheck;
use App\Services\Deployments\InventoryReconciliation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Physical inventory checks over the API: every action on the page,
 * and the display sync's list of monitors to look at.
 */
class InventoryChecksController extends Controller
{
    public function __construct(private InventoryReconciliation $reconciliation) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('deployments.view');

        $data = $request->validate([
            'state' => 'nullable|in:pending,done,all',
            'kind' => 'nullable|in:storage,display,all',
            'round' => 'nullable|string|max:100',
        ]);
        $round = $data['round'] ?? $this->reconciliation->rounds()->first();
        $listing = $this->reconciliation->listing($data['state'] ?? 'all', $data['kind'] ?? 'all', $round);

        return response()->json(Helper::formatStandardApiResponse('success', [
            'round' => $round,
            'pending' => $listing['pending'],
            'done' => $listing['done'],
            'total' => $listing['rows']->count(),
            'rows' => $listing['rows']->map(fn (array $row) => $this->json($row))->all(),
        ], null));
    }

    public function start(Request $request): JsonResponse
    {
        $this->authorize('deployments.edit');

        $round = trim($request->validate(['round' => 'required|string|max:100'])['round']);
        $added = $this->reconciliation->start($round);

        return response()->json(Helper::formatStandardApiResponse('success', ['round' => $round, 'added' => $added],
            trans('admin/deployments/general.recon_started', ['count' => $added, 'round' => $round])));
    }

    public function confirm(Request $request, InventoryCheck $check): JsonResponse
    {
        $this->authorize('deployments.edit');

        $data = $request->validate(WebInventoryChecksController::confirmRules($request));

        return $this->answer(fn () => $this->reconciliation->confirm($check, $data['field'], (int) $data['value'],
            isset($data['expected']) ? (int) $data['expected'] : null, $request->user()), $check);
    }

    public function reopen(InventoryCheck $check): JsonResponse
    {
        $this->authorize('deployments.edit');

        return $this->answer(fn () => $this->reconciliation->reopen($check), $check);
    }

    public function undo(Request $request, InventoryCheck $check): JsonResponse
    {
        $this->authorize('deployments.edit');

        $field = $request->validate(['field' => 'required|in:location,status,display'])['field'];

        return $this->answer(fn () => $this->reconciliation->undo($check, $field, $request->user()), $check);
    }

    public function sameDisplay(Request $request, InventoryCheck $check): JsonResponse
    {
        $this->authorize('deployments.edit');

        $data = $request->validate(['asset_id' => 'required|integer|exists:assets,id']);

        return $this->answer(fn () => $this->reconciliation->sameDisplay($check, (int) $data['asset_id'], $request->user()), $check);
    }

    public function closeDisplay(Request $request, InventoryCheck $check): JsonResponse
    {
        $this->authorize('deployments.edit');

        $data = $request->validate(['notes' => 'required|string|max:2000']);

        return $this->answer(fn () => $this->reconciliation->closeDisplay($check, $data['notes'], $request->user()), $check);
    }

    public function displays(Request $request): JsonResponse
    {
        $this->authorize('deployments.edit');

        $data = $request->validate([
            'displays' => 'present|array|max:500',
            'displays.*.serial' => 'required|string|max:191',
            'displays.*.name' => 'nullable|string|max:191',
            'displays.*.host_name' => 'nullable|string|max:191',
            'displays.*.host_serial' => 'nullable|string|max:191',
            'displays.*.reason' => 'nullable|string|max:2000',
            'displays.*.held_asset_ids' => 'nullable|array|max:50',
            'displays.*.held_asset_ids.*' => 'integer',
        ]);

        $this->reconciliation->reportDisplays($data['displays']);

        $checks = InventoryCheck::where('kind', InventoryCheck::DISPLAY);

        return response()->json(Helper::formatStandardApiResponse('success', [
            'pending' => (clone $checks)->pending()->count(),
            'done' => (clone $checks)->done()->count(),
        ], null));
    }

    private function answer(callable $action, InventoryCheck $check): JsonResponse
    {
        try {
            $action();
        } catch (InvalidArgumentException $e) {
            return response()->json(Helper::formatStandardApiResponse('error', null, $e->getMessage()));
        }

        $row = $this->reconciliation->present(new Collection([$check->fresh(['asset.model'])]))->first();

        return response()->json(Helper::formatStandardApiResponse('success', $this->json($row), null));
    }

    /** @param  array<string, mixed>  $row */
    private function json(array $row): array
    {
        $check = $row['check'];

        return [
            'id' => $check->id,
            'kind' => $check->kind,
            'round' => $check->round,
            'state' => $check->isDone() ? 'done' : 'pending',
            'asset' => $row['asset'] ? ['id' => $row['asset']->id, 'asset_tag' => $row['asset']->asset_tag] : null,
            'serial' => $check->serial ?? $row['asset']?->serial,
            'location' => $this->field($row['fields']['location'] ?? null),
            'status' => $this->field($row['fields']['status'] ?? null),
            'display' => $check->kind === InventoryCheck::DISPLAY ? $check->details : null,
            'last_reported_at' => $check->last_reported_at?->toIso8601String(),
            'notes' => $check->notes,
            'undoable' => $row['undoable'],
            'completed_at' => $check->completed_at?->toIso8601String(),
        ];
    }

    /** @param  array<string, mixed>|null  $field */
    private function field(?array $field): ?array
    {
        return $field ? [
            'id' => $field['id'],
            'name' => $field['name'],
            'confirmed' => $field['confirmed'],
            'confirmed_at' => $field['at']?->toIso8601String(),
        ] : null;
    }
}
