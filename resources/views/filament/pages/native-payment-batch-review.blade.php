<div class="space-y-4">
    <p><strong>PP-{{ $record->id }}</strong> · {{ $record->business_date }} · {{ $record->funding_account }}</p>
    @foreach ($payments as $payment)
        <x-filament::section compact>
            <x-slot name="heading">{{ $payment['doc'] }} · {{ $payment['payee'] }}</x-slot>
            <p>{{ $payment['department'] }} · {{ $payment['recipientBank'] ?? '' }} {{ $payment['recipientAccount'] }}</p>
            <p>{{ __('erp.description') }} · {{ implode(' ', $payment['subject'] ?? []) }}</p>
            <p>{{ __('payment_account_plan.expense') }} · {{ $payment['accounting']['expense']['account_code'] ?? $payment['plannedExpense'] ?? '—' }}</p>
            <p>Rp {{ number_format((float) $payment['amount'], 2, ',', '.') }}</p>
        </x-filament::section>
    @endforeach
    <p><strong>{{ __('payment_batch_panel.total') }} · Rp {{ number_format((float) $total, 2, ',', '.') }}</strong></p>
    @foreach ($balances as $balance)
        <p>{{ $balance['name'] }} ({{ $balance['currency'] }}) ·
            {{ __('payment_batch_panel.before') }} {{ $balance['before'] ?? '—' }} ·
            {{ __('payment_batch_panel.after') }} {{ $balance['after'] ?? '—' }}</p>
    @endforeach
</div>
