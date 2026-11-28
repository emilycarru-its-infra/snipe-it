@extends('layouts/default')

@section('title')
    {{ trans('admin/deployments/general.recon_title') }} @parent
@stop

@section('content')

@include('reports.deployments._reconciliation')

@stop
