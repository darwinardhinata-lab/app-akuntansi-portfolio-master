<select class="form-select form-select-sm" name="funding_account" form="{{ $planForm }}"
        aria-label="{{ __('payment_account_plan.funding') }} {{ $item->no_transaksi }}"
        aria-describedby="{{ $planForm }}-funding-note" required>
    <option value="">{{ __('payment_account_plan.pick_bank') }}</option>
    @foreach($planningBanks as $code => $name)
        <option value="{{ $code }}" @selected((string) $fundingCode === (string) $code)>
            {{ $name }}{{ (string) $code === '111202' ? ' · '.__('payment_account_plan.usd_planning') : '' }}
        </option>
    @endforeach
</select>
<small id="{{ $planForm }}-funding-note" class="text-muted">{{ __('payment_account_plan.usd_planning') }}</small>
