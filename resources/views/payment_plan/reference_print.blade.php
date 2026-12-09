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
        <form method="get">
            @foreach(request()->except('source_language') as $key => $value)
                @if(is_scalar($value))
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endif
            @endforeach
            <label for="print-source-language">Bahasa sumber / Source language / 原文语言</label>
            <select id="print-source-language" name="source_language" onchange="this.form.submit()">
                <option value="id" @selected(($translations['source'] ?? 'id') === 'id')>Indonesia</option>
                <option value="en" @selected(($translations['source'] ?? 'id') === 'en')>English</option>
                <option value="zh_CN" @selected(($translations['source'] ?? 'id') === 'zh_CN')>简体中文</option>
            </select>
        </form>
        @if(!empty($translations['fields']) && !$translations['complete'])
            <p role="status">Sebagian terjemahan belum tersedia. Teks asli tetap tercantum di dokumen.</p>
        @endif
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
            translations: @js($translations ?? null),
        });
    </script>
</body>
</html>
