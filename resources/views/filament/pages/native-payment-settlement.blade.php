<x-filament-panels::page>
    @if(session('success'))
        <p role="status">{{ session('success') }}</p>
    @endif
    @if($errors->any())
        <ul role="alert">
            @foreach($errors->all() as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    @endif

    @if($preview)
        @include('filament.pages.native-payment-journal-preview')
    @endif

    @unless($ready)
        <p>{{ __('payment_settlement_panel.not_ready') }}</p>
    @endunless

    @foreach($payments as $payment => $entry)
        @php($snapshot = $entry['snapshot'])
        @php($paid = $entry['paid'])
        @php($args = ['batch' => $record->id, 'payment' => $payment])
        <x-filament::section>
            <x-slot name="heading">{{ $snapshot['doc'] ?? $payment }} · {{ $snapshot['payee'] ?? '—' }}</x-slot>
            <p>{{ __('payment_settlement_panel.confirmed_amount') }} · Rp {{ number_format((float) ($paid?->amount ?? $snapshot['amount'] ?? 0), 2, ',', '.') }}</p>
            @if($paid)
                <p>{{ $paid->paid_date }} · {{ $paid->bank_reference }}</p>
                <x-filament::link :href="route('payment.erp.panel.proof', $args)">{{ __('payment_settlement_panel.download') }}</x-filament::link>
                @if($paid->journal_id)
                    <p>{{ __('payment_settlement_panel.posted', ['journal' => $paid->journal_id]) }}</p>
                @elseif($entry['canPost'])
                    <x-filament::button tag="a" :href="\App\Filament\Pages\NativePaymentSettlement::getUrl(['batch' => $record->id, 'preview' => $payment])">
                        {{ __('payment_settlement_panel.preview') }}
                    </x-filament::button>
                @endif
            @elseif($entry['canConfirm'])
                @include('filament.pages.native-payment-confirm-form')
            @elseif(!isset($snapshot['accounting']))
                <p>{{ __('payment_settlement_panel.no_basis') }}</p>
            @endif
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
