@if (session('success'))
    <div role="status" class="rounded-lg border border-green-500 p-3">
        {{ session('success') }}
        @if (session('erp_payment_print_request'))
            <x-filament::link :href="route('payment.erp.print', [session('erp_payment_print_request'), 'request'])" target="_blank" rel="noopener">
                {{ __('payment_plan_panel.print_request') }}
            </x-filament::link>
        @endif
    </div>
@endif

@if (session('error') || $errors->any())
    <div role="alert" class="rounded-lg border border-red-500 p-3">
        @if (session('error'))
            <p>{{ session('error') }}</p>
        @endif
        @foreach ($errors->all() as $message)
            <p>{{ $message }}</p>
        @endforeach
    </div>
@endif
