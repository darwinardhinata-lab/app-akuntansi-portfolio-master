<template id="payment-vendor-entry">
    <input type="text" id="payment-vendor-text" name="vendor_toko" class="form-control"
           value="{{ old('vendor_toko') }}" list="payment-vendor-options"
           placeholder="{{ __('payment_plan_form.vendor_prompt') }}" maxlength="100" autocomplete="off"
           aria-label="{{ __('erp.vendor_supplier_required') }}" required>
    <datalist id="payment-vendor-options">
        @foreach(app(\App\Modules\PaymentPlan\Native\VendorOptions::class)->forManual() as $vendor)
            <option value="{{ $vendor }}"></option>
        @endforeach
    </datalist>
</template>
<style>
    #vendor_toko[data-vendor-entry], #vendor_toko[data-vendor-entry] + .select2 {
        display: none !important;
    }
</style>
<script src="{{ asset('payment-plan/vendor-entry.js') }}" defer></script>
