@extends('layouts.app')

@section('top_bar_left')
    <a href="{{ route('helper.index') }}" class="btn btn-sm btn-white border fw-bold shadow-sm text-secondary me-3" style="border-radius: 8px;">
        <i class="fa-solid fa-arrow-left me-1"></i> {{ __('erp.back_btn') }}</a>
    <x-breadcrumb :links="[__('erp.master_data') => '#', __('vendor_customer.title') => route('helper.index'), __('erp.bc_create_new') => null]" />
@endsection

@section('content')
<div class="container-fluid max-w-4xl mx-auto mt-4">
    <div class="card border-0 shadow-sm" style="border-radius: 12px;">
        <div class="card-header bg-white border-bottom p-4">
            <h4 class="fw-bold mb-0 text-dark">{{ __('vendor_customer.create') }}</h4>
        </div>
        <form action="{{ route('helper.store') }}" method="POST" class="card-body p-4">
            @csrf
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label fw-bold small text-muted">{{ __('erp.helper_code_id') }}</label>
                    <input type="text" name="helper_code" maxlength="20" value="{{ old('helper_code') }}" class="form-control fw-bold" placeholder="{{ __('erp.eg_customer_code') }}" required>
                </div>
                <div class="col-md-6">
                    <label for="party-type" class="form-label fw-bold small text-muted">{{ __('vendor_customer.party_type') }}</label>
                    <select name="party_type" id="party-type" class="form-select fw-bold" required>
                        <option value="">{{ __('vendor_customer.choose') }}</option>
                        <option value="vendor" data-position="{{ __('vendor_customer.vendor_position') }}" @selected(old('party_type') === 'vendor')>{{ __('vendor_customer.vendor') }} · {{ __('vendor_customer.vendor_position') }}</option>
                        <option value="customer" data-position="{{ __('vendor_customer.customer_position') }}" @selected(old('party_type') === 'customer')>{{ __('vendor_customer.customer') }} · {{ __('vendor_customer.customer_position') }}</option>
                    </select>
                    <div class="form-text">
                        {{ __('erp.normal_balance_position') }}
                        <output for="party-type" id="party-position" class="fw-bold ms-1" aria-live="polite">—</output>
                    </div>
                    @error('party_type')
                        <div class="text-danger small">{{ $message }}</div>
                    @enderror
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-bold small text-muted">{{ __('erp.entity_store_name') }}</label>
                    <input type="text" name="entity_name" maxlength="100" value="{{ old('entity_name') }}" class="form-control" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-bold small text-muted">{{ __('erp.marketing_pic_name_optional') }}</label>
                    <input type="text" name="marketing_name" maxlength="50" value="{{ old('marketing_name') }}" class="form-control">
                </div>
            </div>
            <hr class="my-4">
            <div class="d-flex justify-content-end gap-2">
                <a href="{{ route('helper.index') }}" class="btn btn-outline-secondary fw-bold px-4">{{ __('erp.cancel') }}</a>
                <button type="submit" class="btn btn-primary fw-bold px-4">{{ __('erp.save_helper_code') }}</button>
            </div>
        </form>
    </div>
</div>
<script>
    (() => {
        const partyType = document.getElementById('party-type');
        const position = document.getElementById('party-position');
        const updatePosition = () => {
            position.textContent = partyType.selectedOptions[0]?.dataset.position || '—';
        };

        partyType.addEventListener('change', updatePosition);
        updatePosition();
    })();
</script>
@endsection
