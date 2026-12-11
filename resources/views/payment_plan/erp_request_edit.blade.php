@extends('layouts.app')

@section('top_bar_left')
    <x-breadcrumb :links="[__('erp.payment_plan') => route('payment.index'), __('payment_request_edit.edit') => null]" />
@endsection

@section('content')
<div class="card">
    <div class="card-header"><h3 class="h5 mb-0">{{ __('payment_request_edit.title') }} · {{ $payment->no_transaksi }}</h3></div>
    <form class="card-body" action="{{ route('payment.erp.requests.update', $payment->id_payment) }}" method="POST">
        @csrf
        @method('PUT')
        <input type="hidden" name="revision" value="{{ $revision }}">
        @if($errors->any())
            <ul class="alert alert-danger mb-3 ps-4" role="alert">
                @foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach
            </ul>
        @endif
        <p class="text-muted">{{ __('erp.division_label') }} · {{ $payment->divisi?->nama_divisi ?? '—' }}</p>
        <div class="row g-3 mb-4">
            <div class="col-md-4">
                <label class="form-label" for="erp-edit-category">{{ __('erp.payment_category_required') }}</label>
                <select class="form-select" id="erp-edit-category" name="kategori_payment" required>
                    @foreach($categories as $category)
                        <option value="{{ $category }}" @selected(old('kategori_payment', $payment->kategori_payment) === $category)>{{ $category }}</option>
                    @endforeach
                </select>
            </div>
            @foreach([
                'tgl_pengajuan' => ['submission_date_required', true],
                'tgl_transaksi' => ['tx_date_required', false],
                'jatuh_tempo' => ['due_date', false],
            ] as $name => [$label, $required])
                <div class="col-md-4">
                    <label class="form-label" for="erp-edit-{{ $name }}">{{ __('erp.'.$label) }}</label>
                    <input class="form-control" id="erp-edit-{{ $name }}" name="{{ $name }}" type="date"
                           value="{{ old($name, substr((string) $payment->$name, 0, 10)) }}" @if($required) required @endif>
                </div>
            @endforeach
            @foreach([
                'vendor_toko' => ['vendor_supplier_required', 100, true],
                'penerima_pj' => ['person_in_charge_required', 100, true],
                'rekening_va' => ['account_virtual_account', 150, false],
                'nama_toko_link' => ['store_name_link', 150, false],
            ] as $name => [$label, $limit, $required])
                <div class="col-md-4">
                    <label class="form-label" for="erp-edit-{{ $name }}">{{ __('erp.'.$label) }}</label>
                    <input class="form-control" id="erp-edit-{{ $name }}" name="{{ $name }}" maxlength="{{ $limit }}"
                           value="{{ old($name, $payment->$name) }}" @if($required) required @endif>
                </div>
            @endforeach
            <div class="col-12">
                <label class="form-label" for="erp-edit-notes">{{ __('erp.general_notes_optional') }}</label>
                <textarea class="form-control" id="erp-edit-notes" name="keterangan" maxlength="5000" rows="2">{{ old('keterangan', $payment->keterangan) }}</textarea>
            </div>
        </div>
        @include('payment_plan.erp_initial_approval')
        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead><tr>
                    <th>{{ __('erp.item_name') }}</th><th>{{ __('erp.notes_required') }}</th>
                    <th>{{ __('erp.qty') }}</th><th>{{ __('erp.unit') }}</th>
                    <th>{{ __('erp.unit_price_rp') }}</th><th>{{ __('payment_request_edit.manual_amount') }}</th>
                    <th>{{ __('payment_request_edit.remove_item') }}</th>
                </tr></thead>
                <tbody id="erp-edit-items">
                    @php
                        $lines = $payment->details->sortBy('id_detail')->map(fn ($line) => ['id' => $line->id_detail] + $line->getAttributes())->values()->all();
                        $lines = collect(old('items', $lines))->filter(fn ($line) => is_array($line))->values();
                    @endphp
                    @foreach($lines as $index => $line)
                        @include('payment_plan.erp_request_edit_item')
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="d-flex flex-wrap justify-content-between gap-2">
            <button id="erp-edit-add-item" type="button" class="btn btn-outline-primary">{{ __('payment_request_edit.add_item') }}</button>
            <div class="d-flex gap-2">
                <a class="btn btn-outline-secondary" href="{{ route('payment.index') }}">{{ __('erp.cancel') }}</a>
                <button type="submit" class="btn btn-primary">{{ __('erp.save_btn') }}</button>
            </div>
        </div>
    </form>
</div>
<table hidden aria-hidden="true">
    <template id="erp-edit-item-template">
        @include('payment_plan.erp_request_edit_item', ['line' => [], 'index' => '__INDEX__'])
    </template>
</table>
<script>
    (() => {
        const rows = document.getElementById('erp-edit-items');
        const template = document.getElementById('erp-edit-item-template');
        let nextIndex = rows.rows.length;
        document.getElementById('erp-edit-add-item').addEventListener('click', () => {
            const row = template.content.cloneNode(true);
            row.querySelectorAll('[name]').forEach(field => {
                field.name = field.name.replace('__INDEX__', nextIndex);
            });
            rows.append(row);
            nextIndex++;
        });
        rows.addEventListener('click', (event) => {
            if (event.target.closest('[data-remove-item]')) {
                event.target.closest('tr').remove();
            }
        });
    })();
</script>
@endsection
