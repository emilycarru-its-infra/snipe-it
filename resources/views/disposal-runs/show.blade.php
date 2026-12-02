@extends('layouts/default')

@section('title')
    {{ trans('admin/deployments/general.disposal_run_number', ['id' => $run->id]) }} @parent
@stop

@section('header_right')
    <a href="{{ route('disposal-runs.index') }}" class="btn btn-sm btn-default">{{ trans('admin/deployments/general.disposal_title') }}</a>
    <a href="{{ route('disposal-runs.csv', $run) }}" class="btn btn-sm btn-default"><i class="fas fa-download" aria-hidden="true"></i> {{ trans('admin/deployments/general.pickup_csv') }}</a>
@stop

@section('content')

@include('disposal-runs._style')

<div class="box box-default">
    <div class="box-header with-border dr-bar">
        <h3 class="box-title">{{ trans('admin/deployments/general.disposal_run_number', ['id' => $run->id]) }}</h3>
        <span class="label label-{{ $run->isOpen() ? 'primary' : 'default' }}">{{ trans('admin/deployments/general.disposal_status_'.$run->status) }}</span>
        @if ($run->receiving_notified_at)
            <span class="text-muted">{{ trans('admin/deployments/general.lease_pickups_receiving_told', ['when' => $run->receiving_notified_at->toDateString()]) }}</span>
        @endif
        @if ($run->picked_up_at)
            <span class="text-muted">{{ trans('admin/deployments/general.disposal_left_by', ['date' => $run->picked_up_at->toDateString(), 'name' => $run->picker?->display_name]) }}</span>
        @endif
    </div>
    <div class="box-body">
        @if ($run->isOpen() && Gate::allows('deployments.edit'))
            <form method="POST" action="{{ route('disposal-runs.update', $run) }}" class="dr-bar">
                @csrf
                @method('PATCH')
                @foreach (['collector' => 'text', 'reference' => 'text', 'scheduled_date' => 'date', 'scheduled_window' => 'text', 'notes' => 'text'] as $field => $type)
                    <div>
                        <label for="dr-{{ $field }}">{{ trans('admin/deployments/general.disposal_'.$field) }}</label>
                        <input type="{{ $type }}" id="dr-{{ $field }}" name="{{ $field }}" class="form-control input-sm"
                               value="{{ old($field, $type === 'date' ? $run->{$field}?->toDateString() : $run->{$field}) }}">
                    </div>
                @endforeach
                <div class="dr-end">
                    <input type="hidden" name="notify_receiving" value="0">
                    <label title="{{ trans('admin/deployments/general.disposal_notify_receiving_hint') }}">
                        <input type="checkbox" name="notify_receiving" value="1" checked> {{ trans('admin/deployments/general.lease_pickups_notify_receiving') }}
                    </label>
                </div>
                <button type="submit" class="btn btn-sm btn-default dr-end">{{ trans('admin/deployments/general.disposal_save') }}</button>
            </form>
            <hr>
            <div class="dr-bar">
                <form method="POST" action="{{ route('disposal-runs.picked-up', $run) }}" class="dr-bar"
                      onsubmit="return confirm({{ \Illuminate\Support\Js::from(trans('admin/deployments/general.disposal_confirm')) }});">
                    @csrf
                    <div>
                        <label for="dr-left">{{ trans('admin/deployments/general.disposal_left_on') }}</label>
                        <input type="date" id="dr-left" name="picked_up_at" class="form-control input-sm" required
                               max="{{ now()->toDateString() }}" value="{{ now()->toDateString() }}">
                    </div>
                    <button type="submit" class="btn btn-sm btn-success dr-end" @disabled($run->assets->isEmpty())>{{ trans('admin/deployments/general.disposal_mark') }}</button>
                </form>
                <form method="POST" action="{{ route('disposal-runs.cancel', $run) }}" class="dr-end"
                      onsubmit="return confirm({{ \Illuminate\Support\Js::from(trans('admin/deployments/general.disposal_confirm_cancel')) }});">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-default">{{ trans('admin/deployments/general.disposal_cancel') }}</button>
                </form>
            </div>
        @else
            @can('deployments.edit')
                @if (in_array($run->status, ['picked_up', 'cancelled'], true))
                    <form method="POST" class="dr-bar" style="margin-bottom:10px;"
                          action="{{ route($run->status === 'picked_up' ? 'disposal-runs.undo-picked-up' : 'disposal-runs.reopen', $run) }}"
                          onsubmit="return confirm({{ \Illuminate\Support\Js::from(trans('admin/deployments/general.'.($run->status === 'picked_up' ? 'disposal_confirm_undo' : 'disposal_confirm_reopen'))) }});">
                        @csrf
                        <button type="submit" class="btn btn-sm btn-default">{{ trans('admin/deployments/general.'.($run->status === 'picked_up' ? 'disposal_undo' : 'disposal_reopen')) }}</button>
                    </form>
                @endif
            @endcan
            <div class="dr-bar">
                @foreach (['collector', 'reference', 'scheduled_window', 'notes'] as $field)
                    @if ($run->{$field})
                        <span><span class="text-muted">{{ trans('admin/deployments/general.disposal_'.$field) }}:</span> {{ $run->{$field} }}</span>
                    @endif
                @endforeach
                @if ($run->scheduled_date)
                    <span><span class="text-muted">{{ trans('admin/deployments/general.disposal_scheduled_date') }}:</span> {{ $run->scheduled_date->toDateString() }}</span>
                @endif
            </div>
        @endif
    </div>
</div>

<div class="box box-default">
    <div class="box-header with-border"><h3 class="box-title">{{ trans('admin/deployments/general.disposal_on_run', ['count' => $run->assets->count()]) }}</h3></div>
    <div class="box-body table-responsive">
        <table class="table table-striped table-condensed dr-table">
            <thead>
                <tr>
                    @include('disposal-runs._device-head')
                    <th>{{ trans('general.status') }}</th>
                    <th>{{ trans('admin/deployments/general.recon_result') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($run->assets->sortBy('asset_tag') as $asset)
                    <tr>
                        @include('disposal-runs._device-cells', ['asset' => $asset])
                        <td>{{ $asset->status?->name }}</td>
                        <td>
                            @if ($run->status === 'picked_up')
                                {{ trans('admin/deployments/general.'.(\App\Models\DisposalRun::wentOn($asset) ? 'disposal_went' : 'disposal_stayed')) }}
                            @elseif ($run->isOpen())
                                @if ($asset->assigned_to)
                                    <span class="label label-warning">{{ trans('admin/deployments/general.disposal_checked_out') }}</span>
                                @endif
                                @can('deployments.edit')
                                    <form method="POST" action="{{ route('disposal-runs.remove', [$run, $asset->id]) }}" style="display:inline;"
                                          onsubmit="return confirm({{ \Illuminate\Support\Js::from(trans('admin/deployments/general.disposal_confirm_remove', ['tag' => $asset->asset_tag])) }});">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-xs btn-default">{{ trans('admin/deployments/general.disposal_remove') }}</button>
                                    </form>
                                @endcan
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

@can('deployments.edit')
    @if ($available->isNotEmpty())
        <form method="POST" action="{{ route('disposal-runs.add', $run) }}" class="box box-default"
              onsubmit="var n = this.querySelectorAll('input[name=&quot;asset_ids[]&quot;]:checked').length; return n > 0 && confirm({{ \Illuminate\Support\Js::from(trans('admin/deployments/general.disposal_confirm_add')) }}.replace(':count', n));">
            @csrf
            <div class="box-header with-border dr-bar">
                <h3 class="box-title">{{ trans('admin/deployments/general.disposal_available', ['count' => $available->count()]) }}</h3>
                <button type="submit" class="btn btn-sm btn-primary" style="margin-left:auto;">{{ trans('admin/deployments/general.disposal_add') }}</button>
            </div>
            <div class="box-body table-responsive">
                <table class="table table-striped table-condensed dr-table">
                    <thead><tr><th></th><th>{{ trans('admin/deployments/general.recon_type') }}</th>@include('disposal-runs._device-head')</tr></thead>
                    <tbody>
                        @foreach ($available as $row)
                            <tr>
                                <td><input type="checkbox" name="asset_ids[]" value="{{ $row['asset']->id }}" aria-label="{{ $row['asset']->asset_tag }}"></td>
                                <td>{{ trans('admin/deployments/general.decom_bucket_'.$row['kind']) }}</td>
                                @include('disposal-runs._device-cells', ['asset' => $row['asset']])
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </form>
    @endif
@endcan

@stop
