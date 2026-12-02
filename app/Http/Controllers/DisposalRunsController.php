<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\DisposalRun;
use App\Services\Deployments\DisposalRuns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Recycling and donation pickups: everything waiting to leave on one page,
 * and a page for each run.
 */
class DisposalRunsController extends Controller
{
    public function __construct(private DisposalRuns $runs) {}

    public function index(): View
    {
        $this->authorize('deployments.view');

        return view('disposal-runs.index', [
            'waiting' => $this->runs->waiting(),
            'runs' => DisposalRun::with('creator')->withCount('assets')
                ->orderByRaw("CASE WHEN status IN ('open', 'scheduled') THEN 0 ELSE 1 END")
                ->orderByDesc('id')
                ->limit(50)
                ->get(),
        ]);
    }

    public function show(DisposalRun $run): View
    {
        $this->authorize('deployments.view');

        $run->load(['assets.model', 'assets.status', 'assets.location', 'assets.defaultLoc', 'creator', 'picker']);

        return view('disposal-runs.show', [
            'run' => $run,
            'available' => $run->isOpen()
                ? $this->runs->waiting()->filter(fn (array $row) => ! $row['run_id'] && ! $row['checked_out'])->values()
                : collect(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('deployments.edit');

        $data = $request->validate([
            'asset_ids' => 'required|array|min:1',
            'asset_ids.*' => 'integer',
        ] + DisposalRuns::detailRules());
        $result = $this->runs->start($data['asset_ids'], $data, $request->user(), $request->boolean('notify_receiving', true));

        if (! $result['run']) {
            return redirect()->route('disposal-runs.index')
                ->with('error', trans('admin/deployments/general.disposal_none_added').' '.$this->reasons($result['skipped']));
        }

        return $this->withSkipped(redirect()->route('disposal-runs.show', $result['run']), $result);
    }

    public function add(Request $request, DisposalRun $run): RedirectResponse
    {
        $this->authorize('deployments.edit');

        $data = $request->validate(['asset_ids' => 'required|array|min:1', 'asset_ids.*' => 'integer']);

        return $this->attempt($run, fn (RedirectResponse $redirect) => $this->withSkipped($redirect, $this->runs->add($run, $data['asset_ids'])));
    }

    public function remove(DisposalRun $run, int $asset): RedirectResponse
    {
        $this->authorize('deployments.edit');

        return $this->attempt($run, function (RedirectResponse $redirect) use ($run, $asset) {
            $this->runs->remove($run, $asset);

            return $redirect->with('success', trans('admin/deployments/general.disposal_removed'));
        });
    }

    public function update(Request $request, DisposalRun $run): RedirectResponse
    {
        $this->authorize('deployments.edit');

        $data = $request->validate(DisposalRuns::detailRules());

        return $this->attempt($run, function (RedirectResponse $redirect) use ($request, $run, $data) {
            $this->runs->update($run, $data, $request->user(), $request->boolean('notify_receiving', true));

            return $redirect->with('success', trans('admin/deployments/general.disposal_saved'));
        });
    }

    public function pickedUp(Request $request, DisposalRun $run): RedirectResponse
    {
        $this->authorize('deployments.edit');

        $request->validate(['picked_up_at' => 'required|date|before_or_equal:today']);

        return $this->attempt($run, function (RedirectResponse $redirect) use ($request, $run) {
            $result = $this->runs->pickedUp($run, $request->date('picked_up_at')->toDateString(), $request->user());
            if ($result['left']) {
                $redirect->with('warning', trans('admin/deployments/general.disposal_left', ['tags' => implode(', ', $result['left'])]));
            }

            return $redirect->with('success', trans('admin/deployments/general.disposal_picked_up', ['count' => $result['picked_up']]));
        });
    }

    public function cancel(DisposalRun $run): RedirectResponse
    {
        $this->authorize('deployments.edit');

        return $this->attempt($run, function (RedirectResponse $redirect) use ($run) {
            $this->runs->cancel($run);

            return $redirect->with('success', trans('admin/deployments/general.disposal_cancelled'));
        });
    }

    /** Take back a pickup recorded by mistake. */
    public function undoPickedUp(Request $request, DisposalRun $run): RedirectResponse
    {
        $this->authorize('deployments.edit');

        return $this->attempt($run, function (RedirectResponse $redirect) use ($request, $run) {
            $result = $this->runs->undoPickedUp($run, $request->user());
            if ($result['left']) {
                $redirect->with('warning', trans('admin/deployments/general.disposal_undo_left', ['tags' => implode(', ', $result['left'])]));
            }

            return $redirect->with('success', trans('admin/deployments/general.disposal_undone', ['count' => $result['restored']]));
        });
    }

    public function reopen(DisposalRun $run): RedirectResponse
    {
        $this->authorize('deployments.edit');

        return $this->attempt($run, function (RedirectResponse $redirect) use ($run) {
            $this->runs->reopen($run);

            return $redirect->with('success', trans('admin/deployments/general.disposal_reopened'));
        });
    }

    public function csv(DisposalRun $run): StreamedResponse
    {
        $this->authorize('deployments.view');

        $assets = $run->assets()->with(['model', 'status', 'location', 'defaultLoc'])->orderBy('asset_tag')->get();

        return response()->streamDownload(function () use ($assets) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Asset Tag', 'Name', 'Model', 'Serial', 'Status', 'Location', 'Picked Up'], escape: '');
            foreach ($assets as $asset) {
                fputcsv($out, array_map($this->csvCell(...), [
                    $asset->asset_tag, $asset->name, $asset->model?->name, $asset->serial, $asset->status?->name,
                    self::locationOf($asset),
                    match (DisposalRun::wentOn($asset)) {
                        null => '',
                        true => 'Yes',
                        false => 'No',
                    },
                ]), escape: '');
            }
            fclose($out);
        }, 'pickup-run-'.$run->id.'.csv', ['Content-Type' => 'text/csv']);
    }

    /** Where the device waits: its current location, or the one it belongs in. */
    public static function locationOf(Asset $asset): ?string
    {
        return $asset->location?->name ?: $asset->defaultLoc?->name;
    }

    /** A name that starts like a formula must not run as one in a spreadsheet. */
    private function csvCell(?string $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    private function attempt(DisposalRun $run, callable $action): RedirectResponse
    {
        $redirect = redirect()->route('disposal-runs.show', $run);

        try {
            return $action($redirect);
        } catch (InvalidArgumentException $e) {
            return $redirect->with('error', $e->getMessage());
        }
    }

    /** @param  array{added: int, skipped: array<string, string>, ...}  $result */
    private function withSkipped(RedirectResponse $redirect, array $result): RedirectResponse
    {
        if ($result['skipped']) {
            $redirect->with('warning', $this->reasons($result['skipped']));
        }

        return $redirect->with('success', trans('admin/deployments/general.disposal_added', ['count' => $result['added']]));
    }

    /** @param  array<string, string>  $skipped */
    private function reasons(array $skipped): string
    {
        return collect($skipped)->map(fn (string $reason, string $tag) => $tag.': '.$reason)->implode(' ');
    }
}
