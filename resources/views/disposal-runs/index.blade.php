@extends('layouts/default')

@section('title')
    {{ trans('admin/deployments/general.disposal_title') }} @parent
@stop

@section('header_right')
    <a href="{{ route('deployments.decommissioning') }}" class="btn btn-sm btn-default">{{ trans('admin/deployments/general.decom_nav') }}</a>
@stop

@section('content')

@include('disposal-runs._style')

<form method="POST" action="{{ route('disposal-runs.store') }}" class="box box-default"
      onsubmit="var n = this.querySelectorAll('input[name=&quot;asset_ids[]&quot;]:checked').length; return n > 0 && confirm({{ \Illuminate\Support\Js::from(trans('admin/deployments/general.disposal_confirm_start')) }}.replace(':count', n));">
    @csrf
    <div class="box-header with-border dr-bar">
        <h3 class="box-title">{{ trans('admin/deployments/general.disposal_waiting', ['count' => $waiting->count()]) }}</h3>
        @can('deployments.edit')
            @if ($waiting->isNotEmpty())
                <button type="submit" class="btn btn-sm btn-primary" style="margin-left:auto;"><i class="fas fa-truck" aria-hidden="true"></i> {{ trans('admin/deployments/general.disposal_start') }}</button>
            @endif
        @endcan
    </div>
    <div class="box-body">
        <p class="text-muted">{{ trans('admin/deployments/general.disposal_help') }}</p>
        @if ($waiting->isEmpty())
            <p class="text-muted" style="margin:0;">{{ trans('admin/deployments/general.disposal_none_waiting') }}</p>
        @else
            <div class="table-responsive">
                <table class="table table-striped table-condensed dr-table">
                    <thead>
                        <tr>
                            <th><input type="checkbox" aria-label="{{ trans('admin/deployments/general.disposal_select_all') }}"
                                       onclick="this.closest('table').querySelectorAll('tbody input[type=checkbox]:not(:disabled)').forEach(box => box.checked = this.checked)"></th>
                            <th>{{ trans('admin/deployments/general.recon_type') }}</th>
                            @include('disposal-runs._device-head')
                            <th>{{ trans('admin/deployments/general.disposal_run') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($waiting as $row)
                            <tr>
                                <td><input type="checkbox" name="asset_ids[]" value="{{ $row['asset']->id }}" aria-label="{{ $row['asset']->asset_tag }}"
                                           @disabled($row['run_id'] || $row['checked_out'])></td>
                                <td>{{ trans('admin/deployments/general.decom_bucket_'.$row['kind']) }}</td>
                                @include('disposal-runs._device-cells', ['asset' => $row['asset']])
                                <td>
                                    @if ($row['run_id'])
                                        <a href="{{ route('disposal-runs.show', $row['run_id']) }}">{{ trans('admin/deployments/general.disposal_run_number', ['id' => $row['run_id']]) }}</a>
                                    @elseif ($row['checked_out'])
                                        <span class="label label-warning">{{ trans('admin/deployments/general.disposal_checked_out') }}</span>
                                        <a href="{{ route('hardware.checkin.create', $row['asset']->id) }}">{{ trans('admin/deployments/general.disposal_check_in') }}</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</form>

<div class="box box-default">
    <div class="box-header with-border"><h3 class="box-title">{{ trans('admin/deployments/general.disposal_runs') }}</h3></div>
    <div class="box-body">
        @if ($runs->isEmpty())
            <p class="text-muted" style="margin:0;">{{ trans('admin/deployments/general.disposal_no_runs') }}</p>
        @else
            <div class="table-responsive">
                <table class="table table-striped table-condensed dr-table">
                    <thead>
                        <tr>
                            <th>{{ trans('admin/deployments/general.disposal_run') }}</th>
                            <th>{{ trans('general.status') }}</th>
                            <th>{{ trans('admin/deployments/general.pickup_col_devices') }}</th>
                            <th>{{ trans('admin/deployments/general.disposal_collector') }}</th>
                            <th>{{ trans('admin/deployments/general.disposal_scheduled') }}</th>
                            <th>{{ trans('admin/deployments/general.disposal_left_on') }}</th>
                            <th>{{ trans('admin/deployments/general.disposal_started_by') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($runs as $run)
                            <tr>
                                <td><a href="{{ route('disposal-runs.show', $run) }}">{{ trans('admin/deployments/general.disposal_run_number', ['id' => $run->id]) }}</a></td>
                                <td>{{ trans('admin/deployments/general.disposal_status_'.$run->status) }}</td>
                                <td>{{ $run->assets_count }}</td>
                                <td>{{ $run->collector }}</td>
                                <td>{{ $run->scheduled_date?->toDateString() }} {{ $run->scheduled_window }}</td>
                                <td>{{ $run->picked_up_at?->toDateString() }}</td>
                                <td>{{ $run->creator?->display_name }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>

@stop
