@php
    $maySubmit = in_array(\App\Modules\PaymentPlan\Native\Workflow::MANAGER, $erpActor['roles'], true)
        && $erpActor['divisions'] !== [];
    $mayPost = in_array(\App\Modules\PaymentPlan\Native\Workflow::ACCOUNTANT, $erpActor['roles'], true)
        && \App\Modules\PaymentPlan\Native\Accounting::enabled();
    $exportFilters = request()->only(['search', 'start_date', 'end_date', 'id_divisi', 'kategori_payment', 'status_payment']);
@endphp
@if(\App\Modules\PaymentPlan\Native\HistoryArchive::availableFor($erpActor))
    <a class="btn btn-outline-secondary" href="{{ route('payment.archive') }}">{{ __('payment_archive.title') }}</a>
@endif
<div class="btn-group">
    <button type="button" class="btn btn-success dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
        <i class="fa-solid fa-file-export me-1"></i> Export
    </button>
    <ul class="dropdown-menu">
        <li><h6 class="dropdown-header">{{ __('erp.quick_submitted_only') }}</h6></li>
        <li><a class="dropdown-item" href="{{ route('payment.erp.export', 'kas-bank') }}">{{ __('erp.kas_bank_export') }}</a></li>
        <li><a class="dropdown-item" href="{{ route('payment.erp.export', 'worklist') }}">{{ __('erp.worklist_manual_ap_dp_deposit') }}</a></li>
        <li><hr class="dropdown-divider"></li>
        <li><h6 class="dropdown-header">{{ __('erp.custom_all_data_filter') }}</h6></li>
        <li><a class="dropdown-item" href="{{ route('payment.erp.export', ['flow' => 'kas-bank', 'all' => 1] + $exportFilters) }}">{{ __('erp.cash_bank_custom_filter') }}</a></li>
        <li><a class="dropdown-item" href="{{ route('payment.erp.export', ['flow' => 'worklist', 'all' => 1] + $exportFilters) }}">{{ __('erp.worklist_manual_custom_filter') }}</a></li>
    </ul>
</div>
@if($mayPost)
    <a class="btn btn-success" href="{{ route('payment.index', ['status_payment' => 'paid']) }}">Posting Jurnal</a>
@else
    <button type="button" class="btn btn-success" disabled title="Memerlukan role Akuntan dan fitur posting aktif">Posting Jurnal</button>
@endif
@if($maySubmit)
    <button type="button" class="btn btn-info text-white" data-bs-toggle="modal" data-bs-target="#erpImportModal">{{ __('erp.import_csv_btn') }}</button>
    <a class="btn btn-primary" href="{{ route('payment.create') }}">{{ __('erp.create_manual_btn') }}</a>
    <a class="btn btn-warning" href="{{ route('payment.erp.employee') }}">Form Karyawan</a>

    <div class="modal fade" id="erpImportModal" tabindex="-1" aria-labelledby="erpImportHeading" aria-hidden="true">
        <div class="modal-dialog">
            <form class="modal-content" method="POST" enctype="multipart/form-data" action="{{ route('payment.erp.import') }}">
                @csrf
                <div class="modal-header">
                    <h2 class="modal-title h5" id="erpImportHeading">Import CSV Payment Plan ERP</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('erp.close_btn') }}"></button>
                </div>
                <div class="modal-body">
                    <a href="{{ route('payment.erp.template') }}">{{ __('erp.download_template_btn') }}</a>
                    <p class="small text-muted">Satu baris per pengajuan. Gunakan titik desimal tanpa pemisah ribuan.</p>
                    <label for="erpPaymentCsv" class="form-label">File CSV</label>
                    <input id="erpPaymentCsv" class="form-control" type="file" name="file_csv" accept=".csv,text/csv" required>
                </div>
                <div class="modal-footer"><button type="submit" class="btn btn-primary">{{ __('erp.start_import') }}</button></div>
            </form>
        </div>
    </div>
@else
    <button type="button" class="btn btn-info text-white" disabled title="Memerlukan role Manager Divisi">{{ __('erp.import_csv_btn') }}</button>
    <button type="button" class="btn btn-primary" disabled title="Memerlukan role Manager Divisi">{{ __('erp.create_manual_btn') }}</button>
    <button type="button" class="btn btn-warning" disabled title="Memerlukan role Manager Divisi">Form Karyawan</button>
@endif
