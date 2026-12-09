@extends('layouts.app')

@section('content')
<div class="container-fluid">
    <div class="d-flex gap-2 flex-wrap mb-3">
        <a class="btn btn-outline-secondary" href="{{ route('payment.index') }}">Kembali ke Payment Plan</a>
        <a class="btn btn-outline-primary" href="{{ route('payment.erp.batch', ['batch' => $record->id, 'print' => 1]) }}" target="_blank" rel="noopener">Cetak Daftar Pembayaran</a>
        @if(session('success'))<span role="status">{{ session('success') }}</span>@endif
    </div>
    @if($errors->any())<p role="alert" class="alert alert-danger">{{ $errors->first() }}</p>@endif
    @include('payment_plan.erp_batch_items')
    @if($accountingEnabled)
        @include('payment_plan.erp_batch_accounting')
    @endif
    <form method="post" action="{{ route('payment.erp.batch.decision', $record->id) }}">
            @csrf
            @if(!$record->director_approved_at && in_array('PPL_DIRECTOR', $actor['roles'], true) && (int) $actor['id'] !== (int) $record->maker_id)
                <button class="btn btn-success" name="decision" value="approve">Setujui Batch Sebagai Direktur</button>
            @endif
            @if($record->director_approved_at && !$record->authorized_at && in_array('PPL_GENERAL_MANAGER', $actor['roles'], true)
                && !in_array((int) $actor['id'], [(int) $record->maker_id, (int) $record->director_id], true))
                <button class="btn btn-success" name="decision" value="authorize">Otorisasi Batch Sebagai General Manager</button>
            @endif
    </form>
</div>
@endsection
