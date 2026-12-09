@extends('layouts.app')

@section('content')
<div class="container-fluid">
    <h1 class="h3">Pratinjau Jurnal Pembayaran</h1>
    <p>{{ $snapshot['doc'] }} · {{ $paid->paid_date }} · {{ $paid->bank_reference }}</p>
    <table class="table">
        <thead><tr><th>COA</th><th>Debit (IDR)</th><th>Kredit (IDR)</th></tr></thead>
        <tbody>
            <tr><td>{{ $snapshot['accounting']['expense']['account_code'] }}</td><td>{{ number_format($paid->amount, 2, ',', '.') }}</td><td>—</td></tr>
            <tr><td>{{ $snapshot['accounting']['funding'] }}</td><td>—</td><td>{{ number_format($paid->amount, 2, ',', '.') }}</td></tr>
        </tbody>
    </table>
    <form method="post" action="{{ route('payment.erp.posting.store', compact('batch', 'payment')) }}">
        @csrf
        <input type="hidden" name="version" value="{{ $paid->version }}">
        <input type="hidden" name="token" value="{{ $token }}">
        <button type="submit" class="btn btn-primary">Posting Jurnal</button>
        <a href="{{ route('payment.erp.batch', $batch) }}">Kembali ke Batch</a>
    </form>
</div>
@endsection
