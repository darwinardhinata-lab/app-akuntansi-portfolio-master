<div class="container-fluid px-0">
    <h1 class="h4">{{ __('payment_plan_form.attachments') }} {{ $payment->no_transaksi }}</h1>
    <a href="{{ $paymentFormBack ?? route('payment.index') }}" class="btn btn-outline-secondary btn-sm">{{ __('erp.back_btn') }}</a>
    <a href="{{ route('payment.erp.print', [$payment->id_payment, 'request']) }}" target="_blank" rel="noopener" class="btn btn-primary btn-sm">
        {{ __('payment_plan_panel.print_request') }}
    </a>

    @if(session('success'))
        <p class="alert alert-success mt-3">{{ session('success') }}</p>
    @endif
    @if($errors->any())
        <p class="alert alert-danger mt-3" role="alert">{{ $errors->first() }}</p>
    @endif
    @if($editable)
        <form class="my-3" method="post" enctype="multipart/form-data"
              action="{{ route(($attachmentRoute ?? 'payment.erp.request-attachments.').'add', $payment->id_payment) }}">
            @csrf
            <label for="add-request-attachment" class="form-label">{{ __('payment_plan_form.add_attachment') }}</label>
            <div class="d-flex gap-2">
                <input id="add-request-attachment" name="attachment" type="file" accept=".pdf,.jpg,.jpeg,.png" required class="form-control">
                <button class="btn btn-success">{{ __('payment_plan_form.upload_attachment') }}</button>
            </div>
        </form>
    @else
        <p class="text-muted mt-3">{{ __('payment_plan_form.attachment_locked') }}</p>
    @endif

    <ul class="list-group my-3">
        @forelse($files as $file)
            <li class="list-group-item">
                <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap">
                    <strong>{{ $file->name }}</strong>
                    <a href="{{ route('payment.erp.request-attachments.preview', [$payment->id_payment, $file->id]) }}"
                       target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm">{{ __('payment_plan_form.preview_file') }}</a>
                </div>

                @if($editable)
                    <div class="d-flex gap-2 mt-2 flex-wrap">
                        <form class="d-flex gap-2" method="post" enctype="multipart/form-data"
                              action="{{ route(($attachmentRoute ?? 'payment.erp.request-attachments.').'replace', [$payment->id_payment, $file->id]) }}">
                            @csrf
                            @method('PATCH')
                            <input name="attachment" aria-label="{{ __('payment_plan_form.replace_file_label', ['file' => $file->name]) }}" type="file"
                                   accept=".pdf,.jpg,.jpeg,.png" required class="form-control form-control-sm">
                            <button class="btn btn-outline-secondary btn-sm">{{ __('payment_plan_form.replace_file') }}</button>
                        </form>
                        <form method="post" action="{{ route(($attachmentRoute ?? 'payment.erp.request-attachments.').'delete', [$payment->id_payment, $file->id]) }}"
                              onsubmit="return confirm(@js(__('payment_plan_form.confirm_remove_attachment')))">
                            @csrf
                            @method('DELETE')
                            <button class="btn btn-outline-danger btn-sm">{{ __('payment_plan_form.remove') }}</button>
                        </form>
                    </div>
                @endif
            </li>
        @empty
            <li class="list-group-item text-muted">{{ __('payment_plan_form.no_attachments') }}</li>
        @endforelse
    </ul>
</div>
