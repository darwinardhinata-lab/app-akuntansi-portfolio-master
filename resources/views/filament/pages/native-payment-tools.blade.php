<x-filament-panels::page>
    @unless($this->tool === 'import')
        {{-- The shared request, document and archive views use Bootstrap. Keep it below Filament's styles. --}}
        <style>
            @layer theme, base, bootstrap, components, utilities;
            @import url('https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css') layer(bootstrap);
        </style>
    @endunless

    @unless($this->tool === 'documents')
        @include('filament.pages.payment-plan-feedback')
    @endunless

    @switch($this->tool)
        @case('request')
            <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
            <div data-bs-theme="light" class="text-gray-950">
                @include('payment_plan.create_content')
            </div>
            @break

        @case('documents')
            <div class="text-body border rounded p-3">
                @include('payment_plan.erp_request_attachments_content')
            </div>
            @break

        @case('archive')
            @include('payment_plan.history_archive_content')
            @break

        @case('import')
            <x-filament::section>
                <form method="POST" action="{{ route('payment.erp.panel.import') }}" enctype="multipart/form-data" class="space-y-4">
                    @csrf
                    <x-filament::link :href="route('payment.erp.template')">{{ __('erp.download_template_btn') }}</x-filament::link>
                    <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('payment_plan_panel.csv_help') }}</p>
                    <div>
                        <label for="payment-csv" class="block text-sm font-medium">{{ __('erp.choose_csv_payment_plan') }}</label>
                        <input id="payment-csv" type="file" name="file_csv" accept=".csv,text/csv" required class="mt-2 block max-w-full">
                    </div>
                    <x-filament::button type="submit">{{ __('erp.start_import') }}</x-filament::button>
                </form>
            </x-filament::section>
            @break
    @endswitch
</x-filament-panels::page>
