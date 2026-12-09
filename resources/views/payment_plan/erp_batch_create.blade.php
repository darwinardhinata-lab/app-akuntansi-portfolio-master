@extends('layouts.app')

@section('content')
<div class="container-fluid">
    <h1 class="h3">Siapkan Batch Pembayaran</h1>
    <a href="{{ route('payment.index') }}" class="btn btn-outline-secondary mb-3">Kembali ke Payment Plan</a>
    @if($errors->any())
        <div role="alert" class="alert alert-danger">{{ $errors->first() }}</div>
    @endif
    @if($payments->isEmpty())
        <p>Belum ada pengajuan yang siap dimasukkan ke batch.</p>
    @else
        <form action="{{ route('payment.erp.batch.store') }}" method="post">
            @csrf
            <div class="row g-3 mb-3">
                <label class="col-md-4">Tanggal bisnis <input type="date" name="business_date" value="{{ old('business_date', now('Asia/Jakarta')->toDateString()) }}" class="form-control" required></label>
                <label class="col-md-4">Rekening sumber
                    <select name="funding_account" class="form-select" required>
                        <option value="">Pilih rekening</option>
                        @foreach($accounts as $account)
                            <option value="{{ $account->account_code }}" @selected(old('funding_account') === $account->account_code)>{{ $account->account_name }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead><tr><th>Pilih</th><th>No. Pengajuan</th><th>Divisi</th><th>Penerima</th><th>Rekening penerima</th><th>Bank penerima</th><th class="text-end">Jumlah (IDR)</th></tr></thead>
                    <tbody>
                        @foreach($payments as $payment)
                            <tr>
                                <td><input type="checkbox" name="payments[]" value="{{ $payment->id_payment }}" aria-label="Pilih {{ $payment->no_transaksi }}" @checked(in_array((string) $payment->id_payment, old('payments', []), true))></td>
                                <td>{{ $payment->no_transaksi }}</td><td>{{ $payment->divisi?->nama_divisi }}</td><td>{{ $payment->penerima_pj }}</td>
                                <td>{{ $payment->rekening_va }}</td>
                                <td><input name="recipient_bank[{{ $payment->id_payment }}]" maxlength="100" class="form-control form-control-sm" value="{{ old('recipient_bank.'.$payment->id_payment) }}" aria-label="Bank penerima {{ $payment->no_transaksi }}"></td>
                                <td class="text-end">{{ number_format($payment->nominal, 2, ',', '.') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <button type="submit" class="btn btn-primary">Simpan Batch dan Siapkan Cetak</button>
        </form>
        <div class="mt-3">{{ $payments->links() }}</div>
    @endif
</div>
@endsection
