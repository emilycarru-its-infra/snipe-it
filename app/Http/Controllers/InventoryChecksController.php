<?php

namespace App\Http\Controllers;

use App\Models\InventoryCheck;
use App\Services\Deployments\InventoryReconciliation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * The actions on the storage page's reconciliation table. Each one answers
 * with the row as it now stands, so the page never loses its place.
 */
class InventoryChecksController extends Controller
{
    public function __construct(private InventoryReconciliation $reconciliation) {}

    public function start(Request $request): RedirectResponse
    {
        $this->authorize('deployments.edit');

        $data = $request->validate(['round' => 'required|string|max:100']);
        $added = $this->reconciliation->start(trim($data['round']));

        return redirect()->to(route('deployments.storage.reconciliation', ['check_round' => trim($data['round'])]))
            ->with('success', trans('admin/deployments/general.recon_started', ['count' => $added, 'round' => $data['round']]));
    }

    public function confirm(Request $request, InventoryCheck $check): JsonResponse
    {
        $this->authorize('deployments.edit');

        $data = $request->validate(self::confirmRules($request));

        return $this->answer(fn () => $this->reconciliation->confirm(
            $check,
            $data['field'],
            (int) $data['value'],
            isset($data['expected']) ? (int) $data['expected'] : null,
            $request->user(),
        ), $check);
    }

    public function reopen(InventoryCheck $check): JsonResponse
    {
        $this->authorize('deployments.edit');

        return $this->answer(fn () => $this->reconciliation->reopen($check), $check);
    }

    /** Take back one confirmation, or a display answer. */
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

    /** @return array<string, string> */
    public static function confirmRules(Request $request): array
    {
        $table = $request->input('field') === 'status' ? 'status_labels' : 'locations';

        return [
            'field' => 'required|in:location,status',
            'value' => "required|integer|exists:{$table},id,deleted_at,NULL",
            'expected' => 'present|nullable|integer',
        ];
    }

    private function answer(callable $action, InventoryCheck $check): JsonResponse
    {
        try {
            $action();
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        $check = $check->fresh(['asset.model', 'locationConfirmer', 'statusConfirmer', 'completer']);

        return response()->json([
            'ok' => true,
            'done' => $check->isDone(),
            'html' => view('reports.deployments._reconciliation-row', [
                'row' => $this->reconciliation->present(new Collection([$check]))->first(),
            ])->render(),
        ]);
    }
}
