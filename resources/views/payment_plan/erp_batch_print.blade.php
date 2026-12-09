<!doctype html>
<html lang="id">
<meta charset="utf-8">
<title>Daftar Pembayaran PP-{{ $record->id }}</title>
<style>
    @page { size: A4 landscape; margin: 8mm; }
    body { font: 9pt Arial, sans-serif; color: #18222a; }
    h1, h2, thead { background: #214f70; color: white; print-color-adjust: exact; }
    h1, h2 { text-align: center; margin: 0; padding: 5px; font-size: 10pt; }
    h1 { font-size: 12pt; }
    .meta { display: flex; justify-content: space-between; margin: 7px 0; }
    table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    th, td { border: 1px solid #53616b; padding: 4px; overflow-wrap: anywhere; }
    th { text-align: center; }
    tr { break-inside: avoid; }
    tbody tr:nth-child(odd), tfoot { background: #eef4f8; print-color-adjust: exact; }
    .number { text-align: right; white-space: nowrap; }
    .warning { padding: 6px; background: #fff1c9; margin: 9px 0; print-color-adjust: exact; }
    .negative { color: #a62020; }
    @media print { button { display: none; } thead { display: table-header-group; } }
</style>
@php
    $money = static fn ($value) => $value === null ? '—' : number_format((float) $value, 2, ',', '.');
    $status = $record->authorized_at ? 'Diotorisasi General Manager' : ($record->director_approved_at ? 'Menunggu otorisasi General Manager' : 'Menunggu persetujuan Direktur');
    $equivalents = collect($balances)->pluck('equivalent');
    $combined = $equivalents->contains(null) ? null : $equivalents->reduce(fn ($sum, $amount) => bcadd($sum, $amount, 2), '0.00');
@endphp
<button type="button" onclick="window.print()">Cetak Daftar Pembayaran</button>
<h1>DAFTAR PEMBAYARAN &amp; SALDO REKENING PERUSAHAAN / LIST OF PAYMENTS AND COMPANY ACCOUNT BALANCES</h1>
<div class="meta"><span>Batch PP-{{ $record->id }} · {{ $record->business_date }}</span><span>Minggu ke-{{ \Carbon\Carbon::parse($record->business_date)->isoWeek() }}</span></div>
<h2>A. REKAP SALDO REKENING / ACCOUNT BALANCE SUMMARY</h2>
<table>
    <colgroup><col style="width:4%"><col style="width:15%"><col style="width:7%"><col style="width:12%"><col style="width:11%"><col style="width:9%"><col style="width:9%"><col style="width:9%"><col style="width:12%"><col style="width:12%"></colgroup>
    <thead><tr><th>No.</th><th>Bank / Rekening</th><th>Mata Uang<br>Currency</th><th>Saldo Awal<br>Beginning Balance</th><th>Rencana Pembayaran<br>Payment Plan</th><th>Total Pembayaran<br>Total Payment</th><th>Total Penerimaan<br>Total Receipts</th><th>Nilai Kurs<br>Exchange Rate</th><th>Saldo Setelah Pembayaran<br>Balance After Payment</th><th>Ekuivalen IDR<br>IDR Equivalent</th></tr></thead>
    <tbody>
        @foreach($balances as $code => $row)
            <tr><td>{{ $loop->iteration }}</td><td>{{ $row['name'] }} ({{ $code }})</td><td>{{ $row['currency'] }}</td>
                <td class="number">{{ $money($row['before'] ?? null) }}</td><td class="number">{{ $money($row['planned'] ?? null) }}</td>
                <td class="number">—</td><td class="number">—</td><td class="number">{{ $money($row['rate'] ?? null) }}</td>
                <td class="number {{ ($row['after'] ?? 0) < 0 ? 'negative' : '' }}">{{ $money($row['after'] ?? null) }}</td>
                <td class="number">{{ $money($row['equivalent'] ?? null) }}</td></tr>
        @endforeach
    </tbody>
    <tfoot><tr><th colspan="9">Total Proyeksi Saldo / Total Projected Balance (IDR)</th><th class="number">{{ $money($combined) }}</th></tr></tfoot>
</table>
<p class="warning">Saldo awal bersumber dari buku besar ERP hingga tanggal bisnis saat batch dibuat. Saldo setelah pembayaran adalah proyeksi. Tanda — menunjukkan angka belum tersedia atau belum direalisasikan. Konversi USD memakai kurs SPOT ERP bila tersedia.</p>
<h2>B. DAFTAR PEMBAYARAN &amp; KETERANGAN / LIST OF PAYMENTS &amp; DETAILS</h2>
<table>
    <colgroup><col style="width:3%"><col style="width:8%"><col style="width:9%"><col style="width:9%"><col style="width:11%"><col style="width:17%"><col style="width:5%"><col style="width:9%"><col style="width:6%"><col style="width:9%"><col style="width:8%"><col style="width:6%"></colgroup>
    <thead><tr><th>No.</th><th>Tanggal<br>Date</th><th>Perusahaan<br>Company</th><th>No. Dokumen<br>Document No.</th><th>Penerima<br>Recipient</th><th>Keperluan Pembayaran<br>Payment Requirements</th><th>Mata Uang<br>Currency</th><th>Nominal Pembayaran<br>Payment Amount</th><th>Penerimaan<br>Receipts</th><th>Status</th><th>Bank / Rekening</th><th>Keterangan</th></tr></thead>
    <tbody>
        @foreach($payments as $payment)
            <tr><td>{{ $loop->iteration }}</td><td>{{ $payment['requestDate'] ?? $record->business_date }}</td><td>Magicase Group Indonesia</td>
                <td>{{ $payment['doc'] }}</td><td>{{ $payment['payee'] }}</td><td>{{ implode(' / ', $payment['purpose'] ?? []) }}</td>
                <td>{{ $payment['currency'] ?? 'IDR' }}</td><td class="number">{{ $money($payment['amount']) }}</td><td>—</td>
                <td>{{ $status }}</td><td>{{ $payment['recipientBank'] }} {{ $payment['recipientAccount'] }}</td><td>{{ $payment['department'] }}</td></tr>
        @endforeach
    </tbody>
    <tfoot><tr><th colspan="7">Total Rencana Pembayaran (IDR)</th><th class="number">{{ $money($total) }}</th><td colspan="4"></td></tr></tfoot>
</table>
<p>Maker: {{ $names[$record->maker_id] ?? '—' }} · Direktur: {{ $names[$record->director_id] ?? '—' }} · GM: {{ $names[$record->authorizer_id] ?? '—' }}</p>
</html>
