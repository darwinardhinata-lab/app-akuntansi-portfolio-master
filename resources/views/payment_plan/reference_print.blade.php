<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $form === 'request' ? 'Formulir Laporan Permohonan / Application Report Form / 请示报告单' : 'Formulir Penyelesaian Bisnis / Settlement Form / 业务结算单' }}</title>
    <link rel="stylesheet" href="{{ asset('payment-plan/reference-forms.css') }}">
</head>
<body>
    <div class="printbar">
        <button type="button" id="print-form" disabled>{{ __('bank_payment.print') }}</button>
        <p id="reference-error" class="reference-error" role="alert" hidden></p>
    </div>
    <main id="printArea" data-form="{{ $form }}"></main>
    <noscript>Aktifkan JavaScript untuk membuka formulir cetak.</noscript>
    <script type="module">
        import { showReferenceForm } from @js(asset('payment-plan/reference-forms.js'));

        showReferenceForm({
            form: @js($form),
            payment: @js($payment),
            files: @js($attachments->all()),
            logo: @js(asset('payment-plan/mgi-logo.png')),
            portraitSettlement: @js($portraitSettlement ?? false),
        });
    </script>
</body>
</html>
