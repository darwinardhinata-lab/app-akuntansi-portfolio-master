<section class="mb-3">
    <h2 class="h5">Konfirmasi Pembayaran dan Jurnal</h2>
    @foreach($payments as $id => $item)
        @php($paid = $confirmations->get($id))
        <div class="border rounded p-3 mb-2">
            <strong>{{ $item['doc'] }}</strong>
            @if(isset($item['accounting']))
                <p>COA Beban {{ $item['accounting']['expense']['account_code'] }} · COA Bank {{ $item['accounting']['funding'] }} · Rp{{ number_format($item['amount'], 2, ',', '.') }}</p>
                @if($item['accounting']['confirmed_direct_operating_expense'] ?? false)
                    <p>Klasifikasi Finance: Beban operasional langsung.</p>
                @endif
                @if($paid)
                    <p>{{ $paid->journal_id ? 'Sudah diposting' : 'Pembayaran terkonfirmasi' }} · {{ $paid->bank_reference }} · {{ $paid->paid_date }}</p>
                    @if($paid->journal_id)
                        <p>Jurnal {{ $paid->journal_id }}</p>
                    @elseif(in_array('PPL_ACCOUNTANT', $actor['roles'], true)
                        && !in_array($actor['id'], [$paid->confirmed_by, $record->maker_id, $record->director_id, $record->authorizer_id], false))
                        <a href="{{ route('payment.erp.posting.preview', ['batch' => $record->id, 'payment' => $id]) }}" class="btn btn-outline-primary">Pratinjau Jurnal</a>
                    @endif
                    <a href="{{ route('payment.erp.proof', ['batch' => $record->id, 'payment' => $id]) }}">Unduh Bukti Pembayaran</a>
                @elseif($record->authorized_at && array_intersect($actor['roles'], ['PPL_FINANCE_STAFF', 'PPL_FINANCE_MANAGER'])
                    && !in_array($actor['id'], [$record->director_id, $record->authorizer_id], false))
                    <form method="post" enctype="multipart/form-data" action="{{ route('payment.erp.confirm', ['batch' => $record->id, 'payment' => $id]) }}" class="row gy-2">
                        @csrf
                        <input type="hidden" name="version" value="0">
                        <label class="col-md-3">Referensi bank <input name="bank_reference" required maxlength="100" class="form-control"></label>
                        <label class="col-md-3">Tanggal bayar <input name="paid_date" type="date" required class="form-control"></label>
                        <label class="col-md-3">Nominal dibayar (IDR) <input name="amount" required inputmode="decimal" class="form-control" value="{{ $item['amount'] }}"></label>
                        <label class="col-md-3">Bukti transfer <input name="proof" type="file" accept="application/pdf,image/png,image/jpeg" required class="form-control"></label>
                        <div><button type="submit" class="btn btn-success">Konfirmasi Pembayaran</button></div>
                    </form>
                @endif
            @else
                <p class="text-muted mb-0">COA belum disetujui pada batch ini.</p>
            @endif
        </div>
    @endforeach
</section>
