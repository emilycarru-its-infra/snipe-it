{{-- One physical check on one line. Needs $row from
     InventoryReconciliation::present(). Every action asks first, and every
     confirmation can be undone. --}}
@php
    $check = $row['check'];
    $asset = $row['asset'];
    $details = $check->details ?? [];
    $isDisplay = $check->kind === \App\Models\InventoryCheck::DISPLAY;
    $name = $isDisplay ? (($details['host_name'] ?? null) ?: ($details['host_serial'] ?? '')) : $asset?->name;
    $model = $isDisplay ? ($details['name'] ?? '') : $asset?->model?->name;
    $tag = $asset?->asset_tag ?: $check->serial;
    $undoUrl = route('deployments.checks.undo', $check);
@endphp
<tr data-check-id="{{ $check->id }}">
    <td>{{ trans('admin/deployments/general.recon_kind_'.$check->kind) }}</td>
    <td class="rc-clip" title="{{ $name }}">{{ $name }}</td>
    <td class="rc-clip" title="{{ $model }}">{{ $model }}</td>
    <td>
        @if ($asset)
            <a class="js-lightbox" href="{{ route('hardware.show', $asset->id) }}">{{ $asset->asset_tag }}</a>
        @endif
    </td>
    <td>{{ $check->serial ?: $asset?->serial }}</td>
    @if ($isDisplay)
        <td colspan="2">
            <div class="rc-line" title="{{ $details['reason'] ?? '' }}">
                @if ($check->isDone())
                    <span class="rc-clip" title="{{ $check->notes }}">{{ $check->notes }}</span>
                @elseif ($row['held']->isNotEmpty())
                    @can('deployments.edit')
                        <button type="button" class="btn btn-xs btn-default rc-same"
                                data-url="{{ route('deployments.checks.same', $check) }}">{{ trans('admin/deployments/general.recon_same') }}</button>
                        <button type="button" class="btn btn-xs btn-default rc-different" @disabled(! $row['held']->first()->assigned_to)>{{ trans('admin/deployments/general.recon_different') }}</button>
                    @endcan
                    <select class="form-control input-sm rc-held" aria-label="{{ trans('admin/deployments/general.recon_held') }}">
                        @foreach ($row['held'] as $held)
                            <option value="{{ $held->id }}"
                                    data-confirm="{{ trans('admin/deployments/general.recon_same_confirm', ['tag' => $held->asset_tag, 'serial' => $check->serial]) }}"
                                    data-checkin-confirm="{{ trans('admin/deployments/general.recon_different_confirm', ['tag' => $held->asset_tag]) }}"
                                    data-checkin="{{ $held->assigned_to ? route('hardware.checkin.create', $held->id) : '' }}">{{ $held->asset_tag }} ({{ $held->serial ?: trans('admin/deployments/general.recon_none') }})</option>
                        @endforeach
                    </select>
                @else
                    <span class="rc-clip">{{ $details['reason'] ?? '' }}</span>
                @endif
            </div>
        </td>
    @else
        @foreach ($row['fields'] as $field => $value)
            <td>
                <div class="rc-line">
                    {{-- Same width on every row, so the values line up. --}}
                    <div class="rc-set">
                        @if ($value['confirmed'])
                            <span class="rc-clip text-success" title="{{ trans('admin/deployments/general.recon_confirmed', ['name' => $value['by'], 'date' => $value['at']->format('Y-m-d')]) }}"><i class="fas fa-check" aria-hidden="true"></i> {{ $value['by'] }}</span>
                            @if (in_array($field, $row['undoable'], true))
                                @can('deployments.edit')
                                    <button type="button" class="btn btn-xs btn-default rc-post"
                                            data-url="{{ $undoUrl }}"
                                            data-body="{{ json_encode(['field' => $field]) }}"
                                            data-confirm="{{ trans('admin/deployments/general.recon_undo_confirm_'.$field, ['tag' => $tag]) }}">{{ trans('admin/deployments/general.recon_undo') }}</button>
                                @endcan
                            @endif
                        @elseif (! $check->isDone() && $asset && ! $asset->trashed())
                            @can('deployments.edit')
                                @if ($value['id'])
                                    <button type="button" class="btn btn-xs btn-success rc-post"
                                            data-url="{{ route('deployments.checks.confirm', $check) }}"
                                            data-body="{{ json_encode(['field' => $field, 'value' => $value['id'], 'expected' => $value['id']]) }}"
                                            data-confirm="{{ trans('admin/deployments/general.recon_confirm_'.$field, ['tag' => $tag, 'value' => $value['name']]) }}">{{ trans('admin/deployments/general.recon_confirm') }}</button>
                                @else
                                    <span class="btn btn-xs btn-success rc-blank" aria-hidden="true">{{ trans('admin/deployments/general.recon_confirm') }}</span>
                                @endif
                                <button type="button" class="btn btn-xs btn-default rc-change"
                                        data-url="{{ route('deployments.checks.confirm', $check) }}"
                                        data-field="{{ $field }}" data-expected="{{ $value['id'] }}"
                                        data-current="{{ $value['name'] ?: trans('admin/deployments/general.recon_none') }}"
                                        data-device="{{ $tag }}">{{ trans('admin/deployments/general.recon_change') }}</button>
                            @endcan
                        @endif
                    </div>
                    <span class="rc-clip" title="{{ $value['name'] }}">{{ $value['label'] ?: trans('admin/deployments/general.recon_none') }}</span>
                </div>
            </td>
        @endforeach
    @endif
    <td>
        <div class="rc-line">
            @if ($check->isDone())
                <span class="label label-success" title="{{ $check->completer?->display_name }}">{{ trans('admin/deployments/general.recon_done') }}</span>
                <span class="text-muted">{{ $check->completed_at->format('Y-m-d') }}</span>
            @else
                <span class="label label-warning"
                      @if ($check->last_reported_at) title="{{ trans('admin/deployments/general.recon_last_reported', ['date' => $check->last_reported_at->format('Y-m-d')]) }}" @endif>{{ trans('admin/deployments/general.recon_pending') }}</span>
            @endif
            @can('deployments.edit')
                @if ($isDisplay && ! $check->isDone())
                    <button type="button" class="btn btn-xs btn-default rc-close"
                            data-url="{{ route('deployments.checks.close', $check) }}"
                            data-device="{{ $tag }}">{{ trans('admin/deployments/general.recon_close') }}</button>
                @elseif ($isDisplay && in_array('display', $row['undoable'], true))
                    <button type="button" class="btn btn-xs btn-default rc-post"
                            data-url="{{ $undoUrl }}"
                            data-body="{{ json_encode(['field' => 'display']) }}"
                            data-confirm="{{ trans('admin/deployments/general.'.(isset($check->undo['display']) ? 'recon_undo_confirm_same' : 'recon_undo_confirm_closed'), ['tag' => $tag]) }}">{{ trans('admin/deployments/general.recon_undo') }}</button>
                @endif
            @endcan
        </div>
    </td>
</tr>
