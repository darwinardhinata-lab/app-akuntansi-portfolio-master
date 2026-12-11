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
                    <thead><tr><th>Pilih</th><th>No. Pengajuan</th><th>Divisi</th><th>Penerima</th><th>Rekening penerima</th><th>Bank penerima</th><th>{{ __('payment_account_plan.funding') }}</th>@if($accountingEnabled)<th>COA Beban</th><th>Klasifikasi Finance</th>@endif<th class="text-end">Jumlah (IDR)</th></tr></thead>
                    <tbody>
                        @foreach($payments as $payment)
                            @php
                                $plan = $plans->get($payment->id_payment);
                                $plannedBank = $plan?->planned_funding_account;
                                $usdPlan = $plannedBank === '111202';
                            @endphp
                            <tr>
                                <td><input type="checkbox" name="payments[]" value="{{ $payment->id_payment }}" aria-label="Pilih {{ $payment->no_transaksi }}" @disabled($usdPlan) @checked(!$usdPlan && in_array((string) $payment->id_payment, old('payments', []), true))></td>
                                <td>{{ $payment->no_transaksi }}</td><td>{{ $payment->divisi?->nama_divisi }}</td><td>{{ $payment->penerima_pj }}</td>
                                <td>{{ $payment->rekening_va }}</td>
                                <td><input name="recipient_bank[{{ $payment->id_payment }}]" maxlength="100" class="form-control form-control-sm" value="{{ old('recipient_bank.'.$payment->id_payment) }}" aria-label="Bank penerima {{ $payment->no_transaksi }}"></td>
                                <td>{{ \App\Modules\PaymentPlan\Native\Workflow::PLANNING_BANKS[$plannedBank] ?? '—' }}
                                    @if($usdPlan)
                                        <span class="d-block small text-muted">{{ __('payment_account_plan.usd_planning') }}</span>
                                    @endif
                                </td>
                                @if($accountingEnabled)
                                    <td><select name="expense_coa[{{ $payment->id_payment }}]" class="form-select form-select-sm"
                                        aria-label="COA beban {{ $payment->no_transaksi }}" @disabled($usdPlan || $plan?->planned_expense_coa)>
                                        <option value="">Pilih COA</option>
                                        @foreach($expenses as $expense)
                                            <option value="{{ $expense->account_code }}" @selected(old('expense_coa.'.$payment->id_payment, $plan?->planned_expense_coa) === $expense->account_code)>
                                                {{ $expense->account_code }} · {{ $expense->account_name }}
                                            </option>
                                        @endforeach
                                    </select></td>
                                    <td><label>
                                        <input type="checkbox" name="direct_operating_expense[{{ $payment->id_payment }}]" value="1"
                                            @checked(old('direct_operating_expense.'.$payment->id_payment))>
                                        Beban operasional langsung tanpa PO, utang AP, PPN, potongan, atau biaya bank terpisah
                                    </label></td>
                                @endif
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
