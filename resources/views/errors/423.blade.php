@extends('layouts/basic')

{{-- Page title --}}
@section('title')
423
@parent
@stop

{{-- Page content --}}

@section('content')
    @include('errors._error-page', [
        'code' => '423',
        'headline' => trans('general.read_only_headline'),
        'message' => trans('general.read_only_message'),
        'action_url' => config('app.url'),
        'action_label' => trans('general.error_back_to_dashboard'),
    ])
@stop
