@extends('layouts.app')

@section('top_bar_left')
    <a href="{{ route('payment.index') }}" class="btn btn-sm btn-white border fw-bold shadow-sm text-secondary me-3" style="border-radius: 8px;">
        <i class="fa-solid fa-arrow-left me-1"></i> {{ __('erp.back_btn') }}</a>
    <x-breadcrumb :links="[__('erp.accounting') => '#', __('erp.payment_plan') => route('payment.index'), __('erp.bc_create_new') => null]" />
@endsection

@section('content')
    @include('payment_plan.create_content')
@endsection
