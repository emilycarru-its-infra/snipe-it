{{-- One physical check. Needs $row from InventoryReconciliation::present(). --}}
@php
    $check = $row['check'];
    $asset = $row['asset'];
    $isDisplay = $check->kind === \App\Models\InventoryCheck::DISPLAY;
@endphp
<tr data-check-id="{{ $check->id }}">
    <td>{{ trans('admin/deployments/general.recon_kind_'.$check->kind) }}</td>
    <td>
        @if ($asset)
            <a class="js-lightbox" href="{{ route('hardware.show', $asset->id) }}">{{ $asset->asset_tag }}</a>
            <div>{{ $asset->name }}</div>
        @endif
        <div class="text-muted">{{ $isDisplay ? ($check->details['name'] ?? '') : $asset?->model?->name }}</div>
        <div class="text-muted">{{ $check->serial ?: $asset?->serial }}</div>
    </td>
    @if ($isDisplay)
        <td colspan="2">
            <div>{{ trans('admin/deployments/general.recon_display_on', ['host' => ($check->details['host_name'] ?? null) ?: ($check->details['host_serial'] ?? '')]) }}</div>
            <div class="text-muted">{{ $check->details['reason'] ?? '' }}</div>
            @if ($check->last_reported_at)
                <div class="text-muted">{{ trans('admin/deployments/general.recon_last_reported', ['date' => $check->last_reported_at->format('Y-m-d')]) }}</div>
            @endif
            @if ($check->notes)
                <div>{{ $check->notes }}</div>
            @endif
            @can('deployments.edit')
                @unless ($check->isDone())
                    @foreach ($row['held'] as $held)
                        <div class="rc-actions">
                            <a class="js-lightbox" href="{{ route('hardware.show', $held->id) }}">{{ $held->asset_tag }}</a>
                            <button type="button" class="btn btn-xs btn-default rc-post"
                                    data-url="{{ route('deployments.checks.same', $check) }}"
                                    data-body="{{ json_encode(['asset_id' => $held->id]) }}"
                                    data-confirm="{{ trans('admin/deployments/general.recon_same_confirm', ['tag' => $held->asset_tag, 'serial' => $check->serial]) }}">{{ trans('admin/deployments/general.recon_same') }}</button>
                            @if ($held->assigned_to)
                                <a class="btn btn-xs btn-default" href="{{ route('hardware.checkin.create', $held->id) }}">{{ trans('admin/deployments/general.recon_different') }}</a>
                            @endif
                        </div>
                    @endforeach
                @endunless
            @endcan
        </td>
    @else
        @foreach ($row['fields'] as $name => $field)
            <td>
                <div>{{ $field['name'] ?: trans('admin/deployments/general.recon_none') }}</div>
                @if ($field['confirmed'])
                    <span class="text-success"><i class="fas fa-check" aria-hidden="true"></i>
                        {{ trans('admin/deployments/general.recon_confirmed', ['name' => $field['by'], 'date' => $field['at']->format('Y-m-d')]) }}</span>
                @elseif (! $check->isDone() && $asset && ! $asset->trashed())
                    @can('deployments.edit')
                        <div class="rc-actions">
                            @if ($field['id'])
                                <button type="button" class="btn btn-xs btn-success rc-post"
                                        data-url="{{ route('deployments.checks.confirm', $check) }}"
                                        data-body="{{ json_encode(['field' => $name, 'value' => $field['id'], 'expected' => $field['id']]) }}">{{ trans('admin/deployments/general.recon_confirm') }}</button>
                            @endif
                            <button type="button" class="btn btn-xs btn-default rc-change"
                                    data-url="{{ route('deployments.checks.confirm', $check) }}"
                                    data-field="{{ $name }}" data-expected="{{ $field['id'] }}"
                                    data-device="{{ $asset->asset_tag }}">{{ trans('admin/deployments/general.recon_change') }}</button>
                        </div>
                    @endcan
                @endif
            </td>
        @endforeach
    @endif
    <td>
        @if ($check->isDone())
            <span class="label label-success">{{ trans('admin/deployments/general.recon_done') }}</span>
            <div class="text-muted">{{ $check->completed_at->format('Y-m-d') }} {{ $check->completer?->display_name }}</div>
        @else
            <span class="label label-warning">{{ trans('admin/deployments/general.recon_pending') }}</span>
        @endif
        @can('deployments.edit')
            @if ($isDisplay && ! $check->isDone())
                <div class="rc-actions">
                    <button type="button" class="btn btn-xs btn-default rc-close"
                            data-url="{{ route('deployments.checks.close', $check) }}"
                            data-device="{{ $check->serial }}">{{ trans('admin/deployments/general.recon_close') }}</button>
                </div>
            @elseif (! $isDisplay && $check->isDone())
                <div class="rc-actions">
                    <button type="button" class="btn btn-xs btn-default rc-post"
                            data-url="{{ route('deployments.checks.reopen', $check) }}" data-body="{}">{{ trans('admin/deployments/general.recon_reopen') }}</button>
                </div>
            @endif
        @endcan
    </td>
</tr>
