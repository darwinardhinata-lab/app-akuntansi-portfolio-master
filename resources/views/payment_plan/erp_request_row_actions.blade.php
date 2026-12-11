@php
    use App\Modules\PaymentPlan\Native\RequestMutationController;
    $canManage = (auth()->user()->role === 'ADMIN' || (int) $stage->requester_id === (int) $erpActor['id'])
        && RequestMutationController::isDraft($item, $stage);
@endphp
@if($canManage)
    <a class="btn btn-sm btn-outline-warning" href="{{ route('payment.erp.requests.edit', $item->id_payment) }}">{{ __('payment_request_edit.edit') }}</a>
    <form class="d-inline" method="POST" action="{{ route('payment.erp.requests.destroy', $item->id_payment) }}"
          onsubmit="return confirm(this.dataset.confirm)" data-confirm="{{ __('payment_request_edit.confirm') }}">
        @csrf
        @method('DELETE')
        <input type="hidden" name="revision" value="{{ RequestMutationController::revision($item, $stage) }}">
        <button type="submit" class="btn btn-sm btn-outline-danger">{{ __('erp.delete') }}</button>
    </form>
@else
    <span title="{{ __('payment_request_edit.unavailable') }}">
        <button type="button" class="btn btn-sm btn-outline-warning" disabled>{{ __('payment_request_edit.edit') }}</button>
        <button type="button" class="btn btn-sm btn-outline-danger" disabled>{{ __('erp.delete') }}</button>
    </span>
@endif
