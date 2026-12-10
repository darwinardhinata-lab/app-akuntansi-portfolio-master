@props(['id', 'name' => null, 'multiple' => false, 'compact' => false])

<div class="input-group flex-nowrap {{ $compact ? 'input-group-sm' : '' }}" data-payment-file-picker>
    <input type="file" id="{{ $id }}" class="visually-hidden" @if($name) name="{{ $name }}" @endif
        @if($multiple) multiple @endif accept=".pdf,.jpg,.jpeg,.png" aria-describedby="{{ $id }}-status">
    <label for="{{ $id }}" class="btn btn-outline-secondary text-nowrap">{{ __('payment_plan_form.choose_file') }}</label>
    <span id="{{ $id }}-status" class="form-control border-start-0 text-truncate" data-file-status aria-live="polite">{{ __('payment_plan_form.no_file') }}</span>
</div>
