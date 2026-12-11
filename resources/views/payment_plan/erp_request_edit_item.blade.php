<tr>
    <td>
        <input type="hidden" name="items[{{ $index }}][id]" value="{{ $line['id'] ?? '' }}">
        <input class="form-control form-control-sm" name="items[{{ $index }}][nama_item]" value="{{ $line['nama_item'] ?? '' }}"
               maxlength="255" aria-label="{{ __('erp.item_name') }}">
    </td>
    <td><input class="form-control form-control-sm" name="items[{{ $index }}][keterangan]" value="{{ $line['keterangan'] ?? '' }}"
               maxlength="5000" aria-label="{{ __('erp.notes_required') }}" required></td>
    <td><input class="form-control form-control-sm" name="items[{{ $index }}][qty]" value="{{ $line['qty'] ?? '1' }}"
               type="number" min="0.01" max="99999999.99" step="0.01" aria-label="{{ __('erp.qty') }}" required></td>
    <td><input class="form-control form-control-sm" name="items[{{ $index }}][satuan]" value="{{ $line['satuan'] ?? 'Pcs' }}"
               maxlength="20" aria-label="{{ __('erp.unit') }}"></td>
    <td><input class="form-control form-control-sm" name="items[{{ $index }}][harga_satuan]" value="{{ $line['harga_satuan'] ?? '' }}"
               type="number" min="0" step="0.01" aria-label="{{ __('erp.unit_price_rp') }}"></td>
    <td><input class="form-control form-control-sm" name="items[{{ $index }}][nominal]" value="{{ $line['nominal'] ?? '' }}"
               type="number" min="0" step="0.01" aria-label="{{ __('payment_request_edit.manual_amount') }}"></td>
    <td class="text-center">
        @if(!empty($line['id']))
            <input type="checkbox" class="form-check-input" name="items[{{ $index }}][remove]" value="1"
                   aria-label="{{ __('payment_request_edit.remove_item') }}" @checked($line['remove'] ?? false)>
        @else
            <button type="button" class="btn btn-sm btn-outline-danger" data-remove-item>{{ __('erp.delete') }}</button>
        @endif
    </td>
</tr>
