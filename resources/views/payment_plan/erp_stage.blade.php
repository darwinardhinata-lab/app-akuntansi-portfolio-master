@php
    $label = match (true) {
        $item->status_payment === 'POSTED' => 'Jurnal diposting',
        $item->status_payment === 'PAID' => 'Pembayaran terkonfirmasi',
        (bool) $stage?->authorized_at => 'Diotorisasi General Manager',
        (bool) $stage?->director_approved_at => 'Menunggu otorisasi General Manager',
        (bool) $stage?->batch_id => 'Menunggu approval batch Direktur',
        $stage?->request_status === 'ready' => 'Siap disiapkan Keuangan',
        $stage?->request_status === 'rejected' => 'Ditolak Direktur',
        default => 'Menunggu approval pengajuan',
    };
@endphp
<span class="badge bg-light text-dark border">{{ $label }}</span>
@if($stage && ! $stage->request_approval_required)
    <div class="small text-muted">{{ __('payment_initial_approval.skipped') }}</div>
@endif
@if($stage?->decision_note)
    <div class="small text-wrap">{{ $stage->decision_note }}</div>
@endif
