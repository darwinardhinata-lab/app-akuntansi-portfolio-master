@include('payment_plan.erp_request_row_actions')
<a class="btn btn-sm btn-outline-primary" href="{{ route('payment.erp.print', [$item->id_payment, 'request']) }}" target="_blank" rel="noopener">Pratinjau &amp; Cetak Pengajuan</a>
<a class="btn btn-sm btn-outline-secondary" href="{{ route('payment.erp.request-attachments.index', $item->id_payment) }}">Lampiran</a>
@php $isCentral = (bool) array_intersect($erpActor['roles'], ['PPL_FINANCE_STAFF', 'PPL_FINANCE_MANAGER', 'PPL_DIRECTOR', 'PPL_GENERAL_MANAGER', 'PPL_ACCOUNTANT']); @endphp
@if($stage?->batch_id && $isCentral)
    <a class="btn btn-sm btn-outline-secondary" href="{{ route('payment.erp.batch', $stage->batch_id) }}">Lihat Batch</a>
    @if($item->status_payment === 'PAID' && in_array('PPL_ACCOUNTANT', $erpActor['roles'], true)
        && \App\Modules\PaymentPlan\Native\Accounting::enabled())
        <a class="btn btn-sm btn-outline-primary" href="{{ route('payment.erp.posting.preview', [
            'batch' => $stage->batch_id, 'payment' => $item->id_payment,
        ]) }}">Pratinjau Jurnal</a>
    @endif
@endif
@if($stage && \App\Modules\PaymentPlan\Native\Workflow::mayDecideRequest($stage, $erpActor))
    <form method="POST" action="{{ route('payment.erp.decision', $item->id_payment) }}" class="mt-2">
        @csrf
        <input class="form-control form-control-sm mb-1" name="note" maxlength="500" aria-label="{{ __('payment_plan_panel.request_note') }}" placeholder="{{ __('payment_plan_panel.request_note') }}">
        <button class="btn btn-sm btn-success" name="decision" value="approve">{{ __('payment_plan_panel.approve_request') }}</button>
        <button class="btn btn-sm btn-outline-danger" name="decision" value="reject">{{ __('payment_plan_panel.reject_request') }}</button>
    </form>
@endif
