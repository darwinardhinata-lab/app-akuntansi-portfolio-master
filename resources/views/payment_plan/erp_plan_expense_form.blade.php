<form method="POST" action="{{ route('payment.erp.requests.accounts', $item->id_payment) }}" id="{{ $planForm }}">
    @csrf
    @method('PATCH')
    <input type="hidden" name="revision" value="{{ $erpWorkflow::accountPlanRevision($stage) }}">
    <select class="form-select form-select-sm" name="expense_coa"
            aria-label="{{ __('payment_account_plan.expense') }} {{ $item->no_transaksi }}" required>
        <option value="">{{ __('payment_account_plan.pick_expense') }}</option>
        @foreach($expenseAccounts as $code => $name)
            <option value="{{ $code }}" @selected((string) $expenseCode === (string) $code)>{{ $code }} · {{ $name }}</option>
        @endforeach
    </select>
    <button class="btn btn-sm btn-outline-primary mt-1" type="submit">{{ __('payment_account_plan.save') }}</button>
</form>
