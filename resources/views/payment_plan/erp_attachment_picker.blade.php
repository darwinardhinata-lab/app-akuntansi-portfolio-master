@php
    $appFileLimit = 5 * 1024 * 1024;
    $phpFileLimit = ini_parse_quantity(ini_get('upload_max_filesize'));
    $fileLimit = $phpFileLimit > 0 ? min($appFileLimit, $phpFileLimit) : $appFileLimit;
    $postLimit = ini_parse_quantity(ini_get('post_max_size'));
@endphp
<section class="border rounded p-3 mb-3" aria-labelledby="request-attachments-title">
    <h6 id="request-attachments-title"> {{ __('payment_plan_form.attachments') }}</h6>
    <p class="text-muted small mb-2">{{ __('payment_plan_form.attachment_help', ['limit' => round($fileLimit / 1048576, 1)]) }}</p>
    <x-payment-file-picker id="request-attachment-picker" multiple />
    <input id="request-attachment-files" type="file" name="request_attachments[]" multiple hidden>
    <p id="request-attachment-error" class="text-danger small mt-2" role="alert">
        {{ $errors->first('request_attachments') ?: $errors->first('request_attachments.*') }}
    </p>
    <ul id="request-attachment-list" class="list-group"></ul>
</section>
<script>
    (() => {
        const picker = document.getElementById('request-attachment-picker');
        const input = document.getElementById('request-attachment-files');
        const status = document.getElementById('request-attachment-picker-status');
        const list = document.getElementById('request-attachment-list');
        const error = document.getElementById('request-attachment-error');
        const entries = [];
        const fileLimit = @js($fileLimit);
        const batchLimit = @js($postLimit > 0 ? max(0, $postLimit - 524288) : 50 * 1024 * 1024);
        const totalBytes = () => entries.reduce((total, entry) => total + entry.file.size, 0);

        function valid(file, replacing = 0) {
            if (file.size > fileLimit ||
                !['application/pdf', 'image/jpeg', 'image/png'].includes(file.type)) {
                error.textContent = @js(__('payment_plan_form.invalid_file'));
                return false;
            }
            if (totalBytes() - replacing + file.size > batchLimit) {
                error.textContent = @js(__('payment_plan_form.batch_limit'));
                return false;
            }
            return true;
        }

        function sync() {
            const transfer = new DataTransfer();
            entries.forEach(({ file }) => transfer.items.add(file));
            input.files = transfer.files;
            status.textContent = entries.length
                ? @js(__('payment_plan_form.file_count')).replace(':count', entries.length)
                : @js(__('payment_plan_form.no_file'));
            list.replaceChildren();
            entries.forEach(({ file, url }, index) => {
                const row = document.createElement('li');
                row.className = 'list-group-item d-flex align-items-center gap-2 flex-wrap';
                const name = document.createElement('span');
                name.textContent = file.name;
                const preview = document.createElement('a');
                preview.href = url;
                preview.target = '_blank';
                preview.rel = 'noopener';
                preview.className = 'btn btn-outline-primary btn-sm';
                preview.textContent = @js(__('payment_plan_form.preview'));
                const replace = document.createElement('button');
                replace.type = 'button';
                replace.className = 'btn btn-outline-secondary btn-sm';
                replace.textContent = @js(__('payment_plan_form.replace'));
                replace.addEventListener('click', () => {
                    const chooser = document.createElement('input');
                    chooser.type = 'file';
                    chooser.accept = picker.accept;
                    chooser.addEventListener('change', () => {
                        const next = chooser.files[0];
                        if (!next || !valid(next, file.size)) return;
                        error.textContent = '';
                        URL.revokeObjectURL(url);
                        entries[index] = { file: next, url: URL.createObjectURL(next) };
                        sync();
                    }, { once: true });
                    chooser.click();
                });
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'btn btn-outline-danger btn-sm';
                remove.textContent = @js(__('payment_plan_form.remove'));
                remove.addEventListener('click', () => {
                    URL.revokeObjectURL(url);
                    entries.splice(index, 1);
                    error.textContent = '';
                    sync();
                });
                row.append(name, preview, replace, remove);
                list.append(row);
            });
        }

        picker.addEventListener('change', () => {
            error.textContent = '';
            for (const file of picker.files) {
                if (entries.length >= 10) {
                    error.textContent = @js(__('payment_plan_form.file_limit'));
                    break;
                }
                if (valid(file)) entries.push({ file, url: URL.createObjectURL(file) });
            }
            picker.value = '';
            sync();
        });
        window.addEventListener('pagehide', event => {
            if (!event.persisted) entries.forEach(({ url }) => URL.revokeObjectURL(url));
        });
    })();
</script>
