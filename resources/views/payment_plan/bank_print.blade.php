<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $payload['doc'] ?? $row->id }}</title>
    <style>
        body{font:14px Arial,sans-serif;color:#111;margin:24px}table{width:100%;border-collapse:collapse;margin:16px 0}th,td{border:1px solid #bbb;padding:8px;text-align:left;overflow-wrap:anywhere}pre{white-space:pre-wrap;overflow-wrap:anywhere}h1{font-size:22px}@media print{.no-print{display:none}body{margin:0}thead{display:table-header-group}tr{break-inside:avoid}}@page{size:A4;margin:16mm}
    </style>
        <style>.photo{break-inside:avoid;margin:16px 0}.photo img{display:block;max-width:100%;max-height:190mm;object-fit:contain}.photo figcaption{overflow-wrap:anywhere}.print-sheet>tbody>tr>td{border:0;padding:0}.print-sheet>thead th{border:0}.print-items{table-layout:fixed}.print-items .numeric{white-space:nowrap;overflow-wrap:normal;text-align:right}.print-items .item-total{break-inside:avoid}h2{break-after:avoid}.accounting{break-before:page}pre{font-size:11px} @media print{.photo{break-before:page}.print-sheet{margin:0}.print-sheet>tbody>tr{break-inside:auto}}</style>
    <style>
        .signature-group{break-inside:avoid;page-break-inside:avoid;margin:18px 0}.signature-grid{table-layout:fixed}.signature-grid td{vertical-align:top;width:33.33%}.signature-grid strong,.signature-grid small{display:block;overflow-wrap:anywhere}.manual-space{height:20mm;border-bottom:1px dotted #777;margin:6px 0}.signature-note{font-size:11px;overflow-wrap:anywhere}.signature-grid small{margin-top:4px}@media screen and (max-width:600px){.signature-grid,.signature-grid tbody,.signature-grid tr,.signature-grid td{display:block;width:auto}.signature-grid td{margin-bottom:8px}}
    </style>
    <style>
        @media screen and (max-width:600px){body{margin:14px}.print-sheet{table-layout:fixed}.print-items th,.print-items td{padding:4px}.print-items .numeric{white-space:normal;overflow-wrap:anywhere}}
    </style>
    <style>
        h1{overflow-wrap:anywhere}.print-items .numeric{white-space:normal;overflow-wrap:anywhere}.accounting{break-before:auto}
        @page settlement{size:A4 landscape;margin:14mm}
        @media print{
            body{font-size:11pt;font-family:Arial,"Microsoft YaHei","Noto Sans CJK SC",sans-serif}
            h1{font-size:15pt}.settlement-sheet,.evidence-sheet{page:settlement;break-before:page}
            th,td{padding:4px 6px}.signature-group{margin:10px 0}.signature-grid{margin:6px 0}
        }
    </style>
</head>
<body data-bank-request-id="{{ $row->id }}" data-bank-doc="{{ $payload['doc'] ?? $row->id }}">
    <button class="no-print" onclick="window.print()">{{ __('bank_payment.print') }}</button>
    <main><section class="request-sheet">
    <h1>{{ \App\Modules\Platform\Support\MgiFreshStartPolicy::NAME }} · {{ __('bank_payment.title') }} — {{ $payload['doc'] ?? $row->id }}</h1>
    <p>{{ __('bank_payment.status') }}: {{ __('bank_payment.statuses.'.$row->status) }} · {{ __('bank_payment.version') }}: {{ $row->version }}</p>
    <table>
        @foreach(['payee','amount','currency','due'] as $field)
            <tr><th>{{ __('bank_payment.'.$field) }}</th><td>{{ $payload[$field] ?? '—' }}</td></tr>
        @endforeach
        <tr><th>{{ __('bank_payment.bank') }}</th><td>{{ $payload['recipientBank'] ?? '—' }}</td></tr>
        <tr><th>{{ __('bank_payment.account') }}</th><td>{{ $payload['recipientAccount'] ?? '—' }}</td></tr>
        @if(!empty($payload['invoice']))
            <tr><th>{{ __('bank_payment.ap_source') }}</th><td>{{ $payload['invoice'] }}</td></tr>
        @endif
    </table>
    @foreach(['subject','purpose'] as $field)
        <h2>{{ __('bank_payment.'.$field) }}</h2>
        @foreach((array) ($payload[$field] ?? []) as $text)<p>{{ $text }}</p>@endforeach
    @endforeach
    <h2>{{ __('bank_payment.items') }}</h2>
    <table class="print-items"><colgroup><col style="width:6%"><col style="width:49%"><col style="width:12%"><col style="width:16%"><col style="width:17%"></colgroup><thead><tr><th>#</th><th>{{ __('bank_payment.subject') }}</th><th>{{ __('bank_payment.qty') }}</th><th>{{ __('bank_payment.unitPrice') }}</th><th>{{ __('bank_payment.amount') }}</th></tr></thead><tbody>
    @foreach($payload['lines'] ?? [] as $item)
        <tr class="print-item"><td class="numeric">{{ $loop->iteration }}</td><td>@foreach((array) ($item['description'] ?? []) as $text)<div>{{ $text }}</div>@endforeach</td><td class="numeric">{{ $item['qty'] ?? '' }}</td><td class="numeric">{{ $item['unitPrice'] ?? '' }}</td><td class="numeric">{{ $item['total'] ?? '' }}</td></tr>
    @endforeach
        <tr class="item-total"><th colspan="4">{{ __('bank_payment.item_total') }}</th><td class="numeric">{{ $payload['amount'] ?? '—' }}<br>{{ $payload['currency'] ?? '' }}</td></tr>
    </tbody></table>
    @include('payment_plan.bank_signatures', ['signatureSheet' => 'request'])
    </section>
    @if(!empty($payload['settlement']))
    <section class="settlement-sheet">
    <h1>{{ $payload['doc'] ?? $row->id }} · {{ __('bank_payment.settlement_signatures') }}</h1>
    @include('payment_plan.bank_signatures', ['signatureSheet' => 'settlement'])
    <h2 class="accounting">{{ __('bank_payment.approved_basis') }}</h2>
    @php($basis = $payload['accountingApproval']['basis'] ?? [])
    <table>
        @if(isset($basis['settings_version']))
            <tr data-approved-settings-version><th>{{ __('bank_payment.basis_settings_version') }}</th><td>{{ $basis['settings_version'] }}</td></tr>
        @endif
        <tr><th>{{ __('bank_payment.basis_approved_by') }}</th><td>{{ $payload['accountingApproval']['actor_id'] ?? '—' }}</td></tr>
        <tr><th>{{ __('bank_payment.basis_approved_at') }}</th><td>{{ $payload['accountingApproval']['approved_at'] ?? '—' }}</td></tr>
        @foreach(['base','vat','withholding','fees'] as $field)
            <tr><th>{{ __('bank_payment.'.$field) }}</th><td>{{ $basis['settlement'][$field] ?? '—' }}</td></tr>
        @endforeach
        <tr><th>{{ __('bank_payment.gross') }}</th><td>{{ $basis['settlement']['gross'] ?? '—' }}</td></tr>
        <tr><th>{{ __('bank_payment.debit') }}</th><td>{{ $basis['settlement']['debit'] ?? '—' }}</td></tr>
        <tr><th>{{ __('bank_payment.paid_date') }}</th><td>{{ $payload['paidDate'] ?? '—' }}</td></tr>
        <tr><th>{{ __('bank_payment.source') }}</th><td>{{ $basis['source_account']['name'] ?? '—' }} · {{ $basis['source_account']['number'] ?? '—' }}</td></tr>
        <tr><th>{{ __('bank_payment.ap_source') }}</th><td>{{ $basis['source']['number'] ?? '—' }} · {{ $basis['source']['journal_id'] ?? '—' }}</td></tr>
        @foreach($basis['lines'] ?? [] as $line)
            <tr><th>{{ $line['account_code'] }} · {{ $line['position'] }}</th><td>{{ $line['amount'] }} {{ $basis['currency'] ?? '' }}</td></tr>
        @endforeach
    </table>
    <h2>{{ __('bank_payment.journal') }}</h2>
    <p>{{ $payload['journal']['journalId'] ?? '—' }}
        @if(!empty($payload['journal']['reference'])) · {{ __('bank_payment.reference') }}: {{ $payload['journal']['reference'] }} @endif
    </p>
    </section>
    @endif
    <section class="evidence-sheet">
    <h1>{{ $payload['doc'] ?? $row->id }} · {{ __('bank_payment.private_evidence') }}</h1>
    <h2>{{ __('bank_payment.attachment') }}</h2>
    <table>
        @foreach($payload['attachments'] ?? [] as $attachment)
            <tr><th>{{ __('bank_payment.attachment_kinds.'.($attachment['kind'] ?? 'request')) }}</th><td>{{ $attachment['name'] ?? $attachment['id'] ?? '—' }}</td></tr>
        @endforeach
    </table>
    <h2>{{ __('bank_payment.history') }}</h2>
    <ul>
        @forelse($payload['decisions'] ?? [] as $decision)
            <li>{{ trans('bank_payment.actions.'.$decision['action']) }} · {{ $decision['actor'] ?? '—' }} · {{ $decision['at'] ?? '—' }}
                @if(!empty($decision['reference'])) · {{ __('bank_payment.reference') }}: {{ $decision['reference'] }} @endif
                @if(!empty($decision['reason'])) · {{ __('bank_payment.reason') }}: {{ $decision['reason'] }} @endif
            </li>
        @empty
            <li>{{ __('bank_payment.no_approval') }}</li>
        @endforelse
    </ul>
    @foreach($photos as $photo)
        <figure class="photo"><figcaption>{{ $photo->kind }} · {{ $photo->name }} · {{ __('bank_payment.uploader') }} #{{ $photo->uploader_id }} · {{ $photo->created_at }}<br>SHA-256 {{ $photo->sha256 }}</figcaption>
            <img src="{{ route('payment-plan-v33.download', ['id' => $photo->id, 'preview' => 1]) }}" alt="{{ $photo->name }}">
        </figure>
    @endforeach
    </section></main>
</body>
</html>