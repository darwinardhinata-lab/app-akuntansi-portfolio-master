<form method="POST" enctype="multipart/form-data" action="{{ route('payment.erp.panel.confirm', $args) }}" class="space-y-3">
    @csrf
    <input type="hidden" name="version" value="0">
    <div>
        <label for="reference-{{ $payment }}">{{ __('payment_settlement_panel.reference') }}</label>
        <x-filament::input.wrapper>
            <x-filament::input id="reference-{{ $payment }}" name="bank_reference" maxlength="100" required />
        </x-filament::input.wrapper>
    </div>
    <div>
        <label for="paid-date-{{ $payment }}">{{ __('payment_settlement_panel.paid_date') }}</label>
        <x-filament::input.wrapper>
            <x-filament::input id="paid-date-{{ $payment }}" name="paid_date" type="date" :min="$record->business_date"
                :max="now('Asia/Jakarta')->toDateString()" required />
        </x-filament::input.wrapper>
    </div>
    <div>
        <label for="amount-{{ $payment }}">{{ __('payment_settlement_panel.confirmed_amount') }}</label>
        <x-filament::input.wrapper>
            <x-filament::input id="amount-{{ $payment }}" name="amount" inputmode="decimal" :value="bcadd((string) $snapshot['amount'], '0', 2)" required />
        </x-filament::input.wrapper>
    </div>
    <div>
        <label for="proof-{{ $payment }}">{{ __('payment_settlement_panel.proof') }}</label>
        <input id="proof-{{ $payment }}" type="file" name="proof" accept="application/pdf,image/png,image/jpeg" required>
    </div>
    <x-filament::button type="submit">{{ __('payment_settlement_panel.confirm') }}</x-filament::button>
</form>
