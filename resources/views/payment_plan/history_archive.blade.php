@extends('layouts.app')

@section('top_bar_left')
    <x-breadcrumb :links="[__('erp.accounting') => '#', __('erp.payment_plan') => route('payment.index'), __('payment_archive.title') => null]" />
@endsection

@section('content')
    @include('payment_plan.history_archive_content')
@endsection
