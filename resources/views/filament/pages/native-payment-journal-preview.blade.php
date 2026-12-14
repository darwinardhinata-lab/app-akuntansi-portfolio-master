<x-filament::section>
    <x-slot name="heading">{{ __('payment_settlement_panel.preview') }} · {{ $preview['snapshot']['doc'] }}</x-slot>
    <p>{{ $preview['paid']->paid_date }} · {{ $preview['paid']->bank_reference }}</p>
    <table class="w-full text-start">
        <thead><tr><th scope="col">COA</th><th scope="col">{{ __('payment_settlement_panel.debit') }}</th><th scope="col">{{ __('payment_settlement_panel.credit') }}</th></tr></thead>
        <tbody>
            <tr>
                <td>{{ $preview['snapshot']['accounting']['expense']['account_code'] }}</td>
                <td>{{ number_format((float) $preview['paid']->amount, 2, ',', '.') }}</td><td>—</td>
            </tr>
            <tr>
                <td>{{ $preview['snapshot']['accounting']['funding'] }}</td>
                <td>—</td><td>{{ number_format((float) $preview['paid']->amount, 2, ',', '.') }}</td>
            </tr>
        </tbody>
    </table>
    <form method="POST" action="{{ route('payment.erp.panel.post', ['batch' => $record->id, 'payment' => $this->previewPayment]) }}">
        @csrf
        <input type="hidden" name="version" value="{{ $preview['paid']->version }}">
        <input type="hidden" name="token" value="{{ $preview['token'] }}">
        <x-filament::button type="submit">{{ __('payment_settlement_panel.post') }}</x-filament::button>
    </form>
</x-filament::section>
