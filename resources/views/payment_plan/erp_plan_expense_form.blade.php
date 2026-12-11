@once
    @push('styles')
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css">
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css">
    @endpush
    @push('scripts')
        <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
        <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
        <script>
            if (window.jQuery?.fn?.select2) {
                const expenseSelects = window.jQuery('select[data-expense-coa-search]');
                expenseSelects.select2({
                    theme: 'bootstrap-5',
                    width: '100%',
                    minimumResultsForSearch: 0,
                    language: {
                        noResults: () => @js(__('erp.coa_not_found'))
                    }
                });
                expenseSelects.on('select2:open', () => {
                    document.querySelector('.select2-container--open .select2-search__field')?.focus();
                });
            }
        </script>
    @endpush
@endonce

<form method="POST" action="{{ route('payment.erp.requests.accounts', $item->id_payment) }}" id="{{ $planForm }}">
    @csrf
    @method('PATCH')
    <input type="hidden" name="revision" value="{{ $erpWorkflow::accountPlanRevision($stage) }}">
    <select class="form-select form-select-sm" name="expense_coa" data-expense-coa-search
            aria-label="{{ __('payment_account_plan.expense') }} {{ $item->no_transaksi }}" required>
        <option value="">{{ __('payment_account_plan.pick_expense') }}</option>
        @foreach($expenseAccounts as $code => $name)
            <option value="{{ $code }}" @selected((string) $expenseCode === (string) $code)>{{ $code }} · {{ $name }}</option>
        @endforeach
    </select>
    <button class="btn btn-sm btn-outline-primary mt-1" type="submit">{{ __('payment_account_plan.save') }}</button>
</form>
