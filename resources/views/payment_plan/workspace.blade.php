@extends('layouts.app')

@section('title', __('erp.payment_plan'))

@section('content')
    <h1 class="h3 mb-3">{{ __('erp.payment_plan') }}</h1>
    <h2 class="h5">{{ __('bank_payment.title') }}</h2>
    @include('payment_plan.bank_content')
@endsection