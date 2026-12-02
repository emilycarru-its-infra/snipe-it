{{-- Physical inventory reconciliation: the devices to go and look at. Needs
     $checks, $checkRounds, $checkRound, $checkState, $checkKind, $checkPage,
     $allLocations and $allStatuses. --}}
@php
    $checkAnchor = $checkPage === 'deployments.storage' ? '#reconciliation' : '';
    $checkUrl = fn (array $with) => route($checkPage, array_filter(array_merge([
        'check_state' => $checkState,
        'check_kind' => $checkKind,
        'check_round' => $checkRound,
    ], $with))).$checkAnchor;
    $stateCounts = ['pending' => $checks['pending'], 'done' => $checks['done'], 'all' => $checks['pending'] + $checks['done']];
@endphp
<style>
    .rc-bar { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; }
    .rc-line { display: flex; align-items: center; gap: 6px; }
    .rc-set { display: flex; align-items: center; gap: 6px; flex: 0 0 176px; width: 176px; }
    .rc-set .rc-clip { max-width: 112px; }
    .rc-blank { visibility: hidden; }
    .rc-line .rc-held { width: auto; max-width: 280px; height: 26px; padding: 2px 6px; }
    #reconciliation th, #reconciliation td { vertical-align: middle; white-space: nowrap; }
    #reconciliation .rc-clip { max-width: 260px; overflow: hidden; text-overflow: ellipsis; }
</style>

<div class="box box-default" id="reconciliation" data-state="{{ $checkState }}">
    <div class="box-header with-border rc-bar">
        <h3 class="box-title" style="margin:0;">{{ trans('admin/deployments/general.recon_title') }}</h3>
        <div class="btn-group" role="group" aria-label="{{ trans('admin/deployments/general.recon_filter_state') }}">
            @foreach ($stateCounts as $state => $count)
                <a class="btn btn-sm btn-default {{ $checkState === $state ? 'active' : '' }}" href="{{ $checkUrl(['check_state' => $state]) }}"
                   @if ($checkState === $state) aria-current="true" @endif>{{ trans('admin/deployments/general.recon_'.$state) }} (<span data-rc-count="{{ $state }}">{{ $count }}</span>)</a>
            @endforeach
        </div>
        <div class="btn-group" role="group" aria-label="{{ trans('admin/deployments/general.recon_filter_kind') }}">
            @foreach (['all', 'storage', 'display'] as $kind)
                <a class="btn btn-sm btn-default {{ $checkKind === $kind ? 'active' : '' }}" href="{{ $checkUrl(['check_kind' => $kind]) }}"
                   @if ($checkKind === $kind) aria-current="true" @endif>{{ trans('admin/deployments/general.recon_kind_'.$kind) }}</a>
            @endforeach
        </div>
        @if ($checkRounds->count() > 1)
            <form method="GET" action="{{ route($checkPage).$checkAnchor }}" class="form-inline">
                <input type="hidden" name="check_state" value="{{ $checkState }}">
                <input type="hidden" name="check_kind" value="{{ $checkKind }}">
                <select name="check_round" class="form-control input-sm" onchange="this.form.submit()" aria-label="{{ trans('admin/deployments/general.recon_round') }}">
                    @foreach ($checkRounds as $round)
                        <option value="{{ $round }}" @selected($round === $checkRound)>{{ $round }}</option>
                    @endforeach
                </select>
            </form>
        @elseif ($checkRound)
            <span class="text-muted">{{ $checkRound }}</span>
        @endif
        @if ($checkPage === 'deployments.storage')
            <a class="btn btn-sm btn-default" href="{{ route('deployments.storage.reconciliation') }}">{{ trans('admin/deployments/general.recon_open') }}</a>
        @endif
        @can('deployments.edit')
            <form method="POST" action="{{ route('deployments.checks.start') }}" class="form-inline" style="margin-left:auto;">
                @csrf
                <input type="text" name="round" class="form-control input-sm" required maxlength="100" style="min-width:270px;"
                       placeholder="{{ trans('admin/deployments/general.recon_round_placeholder') }}"
                       aria-label="{{ trans('admin/deployments/general.recon_round') }}">
                <button type="submit" class="btn btn-sm btn-primary">{{ trans('admin/deployments/general.recon_start') }}</button>
            </form>
        @endcan
    </div>
    <div class="box-body">
        <p class="text-muted">{{ trans('admin/deployments/general.recon_help') }}</p>
        <div class="alert alert-danger" id="rc-error" role="alert" style="display:none;"></div>
        @if ($checks['rows']->isEmpty())
            <p class="text-muted" style="margin:0;">{{ trans('admin/deployments/general.'.($checkRound || $stateCounts['all'] ? 'recon_empty' : 'recon_no_round')) }}</p>
        @else
            <div class="table-responsive">
                <table class="table table-striped table-condensed" style="margin-bottom:0;">
                    <thead>
                        <tr>
                            <th>{{ trans('admin/deployments/general.recon_type') }}</th>
                            <th>{{ trans('general.name') }}</th>
                            <th>{{ trans('admin/deployments/general.model') }}</th>
                            <th>{{ trans('general.asset_tag') }}</th>
                            <th>{{ trans('admin/hardware/form.serial') }}</th>
                            <th>{{ trans('general.location') }}</th>
                            <th>{{ trans('general.status') }}</th>
                            <th>{{ trans('admin/deployments/general.recon_result') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($checks['rows'] as $row)
                            @include('reports.deployments._reconciliation-row', ['row' => $row])
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>

@can('deployments.edit')
<div class="modal fade" id="rc-modal" tabindex="-1" role="dialog" aria-labelledby="rc-modal-title">
    <div class="modal-dialog" role="document">
        <form class="modal-content" id="rc-form">
            <div class="modal-header">
                <h4 class="modal-title" id="rc-modal-title"></h4>
            </div>
            <div class="modal-body">
                <p id="rc-summary" class="text-muted"></p>
                <p id="rc-missing" class="text-warning" style="display:none;">{{ trans('admin/deployments/general.recon_missing_warning') }}</p>
                <div data-rc-input="location">
                    <label for="rc-location">{{ trans('admin/deployments/general.recon_found_location') }}</label>
                    <select id="rc-location" class="form-control">
                        @foreach ($allLocations as $location)
                            <option value="{{ $location->id }}">{{ $location->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div data-rc-input="status">
                    <label for="rc-status">{{ trans('admin/deployments/general.recon_found_status') }}</label>
                    <select id="rc-status" class="form-control">
                        @foreach ($allStatuses as $status)
                            <option value="{{ $status->id }}" @if (in_array((int) $status->id, $missingStatusIds, true)) data-missing="1" @endif>{{ $status->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div data-rc-input="notes">
                    <label for="rc-notes">{{ trans('admin/deployments/general.recon_found_notes') }}</label>
                    <textarea id="rc-notes" class="form-control" rows="3" maxlength="2000"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">{{ trans('button.cancel') }}</button>
                <button type="submit" class="btn btn-primary">{{ trans('admin/deployments/general.recon_save') }}</button>
            </div>
        </form>
    </div>
</div>
<script nonce="{{ csrf_token() }}">
document.addEventListener('DOMContentLoaded', function () {
    var box = document.getElementById('reconciliation');
    var error = document.getElementById('rc-error');
    var form = document.getElementById('rc-form');
    var csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    var failed = @json(trans('admin/deployments/general.recon_failed'));
    var pendingChange = null;
    var changeText = @json(trans('admin/deployments/general.recon_change_summary'));
    var fieldNames = @json(['location' => trans('general.location'), 'status' => trans('general.status')]);

    function count(state, delta) {
        var el = box.querySelector('[data-rc-count="' + state + '"]');
        el.textContent = Math.max(0, parseInt(el.textContent, 10) + delta);
    }

    function post(button, url, body) {
        var row = button.closest('tr');
        var wasDone = !! row.querySelector('.label-success');
        error.style.display = 'none';
        button.disabled = true;

        fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrf,
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify(body)
        }).then(function (r) {
            return r.json().then(function (j) {
                if (! r.ok || ! j.ok) { throw new Error(j.error || j.message || failed); }
                return j;
            });
        }).then(function (j) {
            if (j.done !== wasDone) {
                count('done', j.done ? 1 : -1);
                count('pending', j.done ? -1 : 1);
            }
            var state = box.getAttribute('data-state');
            if (state !== 'all' && (state === 'done') !== j.done) {
                row.remove();
                return;
            }
            // Server-rendered and escaped by Blade.
            var holder = document.createElement('tbody');
            holder.innerHTML = j.html;
            row.replaceWith(holder.querySelector('tr'));
        }).catch(function (e) {
            button.disabled = false;
            error.textContent = e.message || failed;
            error.style.display = 'block';
            error.scrollIntoView({ block: 'nearest' });
        });
    }

    function ask(button, field) {
        pendingChange = { button: button, field: field };
        document.getElementById('rc-modal-title').textContent = button.getAttribute('data-device');
        form.querySelectorAll('[data-rc-input]').forEach(function (el) {
            el.style.display = el.getAttribute('data-rc-input') === field ? '' : 'none';
        });
        var input = document.getElementById('rc-' + field);
        input.value = field === 'notes' ? '' : button.getAttribute('data-expected');
        document.getElementById('rc-notes').required = field === 'notes';
        summarize();
        $('#rc-modal').modal('show');
    }

    // Says exactly what saving will do, before it is done.
    function summarize() {
        var summary = document.getElementById('rc-summary');
        var missing = document.getElementById('rc-missing');
        missing.style.display = 'none';
        if (! pendingChange || pendingChange.field === 'notes') { summary.textContent = ''; return; }
        var select = document.getElementById('rc-' + pendingChange.field);
        var picked = select.selectedOptions[0];
        summary.textContent = changeText
            .replace(':tag', pendingChange.button.getAttribute('data-device'))
            .replace(':field', fieldNames[pendingChange.field].toLowerCase())
            .replace(':from', pendingChange.button.getAttribute('data-current'))
            .replace(':to', picked ? picked.textContent.trim() : '');
        if (picked && picked.getAttribute('data-missing')) { missing.style.display = ''; }
    }
    ['rc-location', 'rc-status'].forEach(function (id) {
        document.getElementById(id).addEventListener('change', summarize);
    });

    box.addEventListener('click', function (e) {
        var button = e.target.closest('button');
        if (! button) { return; }
        var held = button.closest('tr')?.querySelector('.rc-held')?.selectedOptions[0];
        if (button.classList.contains('rc-same')) {
            if (! confirm(held.getAttribute('data-confirm'))) { return; }
            post(button, button.getAttribute('data-url'), { asset_id: parseInt(held.value, 10) });
        } else if (button.classList.contains('rc-different')) {
            if (! confirm(held.getAttribute('data-checkin-confirm'))) { return; }
            window.location.href = held.getAttribute('data-checkin');
        } else if (button.classList.contains('rc-post')) {
            var question = button.getAttribute('data-confirm');
            if (question && ! confirm(question)) { return; }
            post(button, button.getAttribute('data-url'), JSON.parse(button.getAttribute('data-body')));
        } else if (button.classList.contains('rc-change')) {
            ask(button, button.getAttribute('data-field'));
        } else if (button.classList.contains('rc-close')) {
            ask(button, 'notes');
        }
    });

    // Only a checked-out monitor can be checked in.
    box.addEventListener('change', function (e) {
        if (! e.target.classList.contains('rc-held')) { return; }
        var different = e.target.closest('tr').querySelector('.rc-different');
        if (different) { different.disabled = ! e.target.selectedOptions[0].getAttribute('data-checkin'); }
    });

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (! pendingChange) { return; }
        var button = pendingChange.button;
        var field = pendingChange.field;
        var value = document.getElementById('rc-' + field).value;
        if (! value) { return; }
        var expected = button.getAttribute('data-expected');
        pendingChange = null;
        $('#rc-modal').modal('hide');
        post(button, button.getAttribute('data-url'), field === 'notes'
            ? { notes: value }
            : { field: field, value: parseInt(value, 10), expected: expected ? parseInt(expected, 10) : null });
    });
});
</script>
@endcan
