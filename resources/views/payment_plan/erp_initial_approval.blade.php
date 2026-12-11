<div class="mb-3">
    <label class="form-label" for="request-initial-approval">{{ __('payment_initial_approval.label') }}</label>
    <select id="request-initial-approval" name="request_initial_approval" class="form-select"
            aria-describedby="request-initial-approval-help">
        <option value="0" @selected(!(bool) old('request_initial_approval', $requestApproval))>{{ __('payment_initial_approval.direct') }}</option>
        <option value="1" @selected((bool) old('request_initial_approval', $requestApproval))>{{ __('payment_initial_approval.director') }}</option>
    </select>
    <p class="form-text" id="request-initial-approval-help">{{ __('payment_initial_approval.help') }}</p>
    @error('request_initial_approval') <p class="text-danger">{{ $message }}</p> @enderror
</div>
