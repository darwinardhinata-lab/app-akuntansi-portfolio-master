<article id="payment-list">
        <h1 class="h3">Daftar Pembayaran / Payment List</h1>
        <p>Batch PP-{{ $record->id }} · {{ $record->business_date }} · Rekening sumber {{ $record->funding_account }}</p>
        <p>{{ $record->authorized_at ? 'Diotorisasi General Manager' : ($record->director_approved_at ? 'Menunggu otorisasi General Manager' : 'Menunggu approval batch Direktur') }}</p>
        <p>
            Maker: {{ $names[$record->maker_id] ?? '—' }} ·
            Direktur: {{ $names[$record->director_id] ?? '—' }} ·
            General Manager: {{ $names[$record->authorizer_id] ?? '—' }}
        </p>
        <div class="table-responsive">
            <table class="table table-bordered align-middle">
                <thead><tr><th>No. Pengajuan</th><th>Divisi</th><th>Penerima</th><th>Bank / Rekening</th><th class="text-end">Jumlah (IDR)</th>@unless($print)<th>Form Settlement</th>@endunless</tr></thead>
                <tbody>
                    @foreach($payments as $id => $payment)
                        <tr><td>{{ $payment['doc'] }}</td><td>{{ $payment['department'] }}</td><td>{{ $payment['payee'] }}</td>
                            <td>{{ $payment['recipientBank'] }} {{ $payment['recipientAccount'] }}</td>
                            <td class="text-end">{{ number_format($payment['amount'], 2, ',', '.') }}</td>
                            @unless($print)<td><a href="{{ route('payment.erp.print', [$id, 'settlement']) }}" target="_blank" rel="noopener">Cetak Settlement</a></td>@endunless
                        </tr>
                    @endforeach
                </tbody>
                <tfoot><tr class="table-dark"><th colspan="4">Total</th><th class="text-end">{{ number_format($total, 2, ',', '.') }}</th>@unless($print)<td></td>@endunless</tr></tfoot>
            </table>
        </div>
    </article>
