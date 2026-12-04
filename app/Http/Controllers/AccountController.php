<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Account;
use App\Models\JournalHeader;
use App\Models\JournalDetail;
use App\Models\SystemLog;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use App\Imports\AccountImport;
use App\Support\NumberParser;

class AccountController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->get('search');
        $coa_type = $request->get('coa_type');
        $report_pos = $request->get('report_pos');

        $query  = Account::query();
        $coaTypes = Account::select('coa_type')->whereNotNull('coa_type')->distinct()->orderBy('coa_type')->pluck('coa_type');

        if (!empty($search)) {
            $query->where(function($q) use ($search) {
                $q->where('account_code', 'like', '%' . $search . '%')
                  ->orWhere('account_name', 'like', '%' . $search . '%');
            });
        }
        
        if (!empty($coa_type)) {
            $query->where('coa_type', $coa_type);
        }
        
        if (!empty($report_pos)) {
            $query->where('report_pos', $report_pos);
        }

        $accounts = $query->withCount(['journalDetails'])
                          ->orderBy('account_code', 'asc')
                          ->paginate(50)
                          ->appends(request()->query());

        return view('account.index', compact('accounts', 'search', 'coaTypes'));
    }

    public function export(Request $request)
    {
        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\AccountExport($request), 
            'coa_export_' . date('YmdHis') . '.xlsx'
        );
    }


    // =========================================================================================
    // FITUR TAMBAH AKUN MANUAL
    // =========================================================================================
    public function create()
    {
        $coaTypes = Account::select('coa_type')->whereNotNull('coa_type')->distinct()->orderBy('coa_type')->pluck('coa_type');
        $currencies = config('platform.multicurrency_enabled')
            ? \App\Modules\Currency\Models\Currency::query()->where('active', true)->orderBy('code')->get() : collect();
        return view('account.create', compact('coaTypes', 'currencies'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'account_code'   => 'required|string|unique:accounts,account_code|max:50',
            'account_name'   => 'required|string|max:255',
            'coa_type'       => 'required|string',
            'normal_balance' => 'required|in:DEBET,KREDIT',
            'report_pos'     => 'required|string'
        ]);

        $attributes = $request->only([
            'account_code',
            'account_name', 
            'coa_type',
            'normal_balance',
            'report_pos'
        ]);
        DB::transaction(function () use ($request, $attributes) {
            $currency = $this->accountCurrencyAttributes($request);
            Account::query()->create(array_merge($attributes, $currency));
            SystemLog::record('CREATE', 'Master COA', 'Menambahkan akun baru: ' . $request->account_code . ' - ' . $request->account_name);
            if (($currency['currency_code'] ?? null) !== null) {
                SystemLog::record('UPDATE', 'Master COA', 'Mata uang akun '.$request->account_code.': NULL → '.$currency['currency_code']);
            }
        });

        return redirect()->route('account.index')->with('success', 'Master akun baru berhasil ditambahkan!');
    }

    public function edit($id)
    {
        $account = Account::where('account_code', $id)->first() ?? Account::findOrFail($id);
        $coaTypes = Account::select('coa_type')->whereNotNull('coa_type')->distinct()->orderBy('coa_type')->pluck('coa_type');
        $currencies = config('platform.multicurrency_enabled')
            ? \App\Modules\Currency\Models\Currency::query()->where('active', true)->orderBy('code')->get() : collect();
        return view('account.edit', compact('account', 'coaTypes', 'currencies'));
    }

    public function update(Request $request, $id)
    {
        $account = Account::where('account_code', $id)->first() ?? Account::findOrFail($id);

        $request->validate([
            'account_name'   => 'required|string|max:255',
            'coa_type'       => 'required',
            'normal_balance' => 'required|in:DEBET,KREDIT',
            'report_pos'     => 'required'
        ]);

        $attributes = $request->only([
            'account_name',
            'coa_type',
            'normal_balance',
            'report_pos'
        ]);
        DB::transaction(function () use ($request, $account, $attributes) {
            $locked = Account::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
            $old = $locked->currency_code;
            $currency = $this->accountCurrencyAttributes($request, $locked);
            $locked->update(array_merge($attributes, $currency));
            SystemLog::record('UPDATE', 'Master COA', 'Mengubah data akun: ' . $locked->account_code . ' - ' . $locked->account_name);
            if (array_key_exists('currency_code', $currency) && $old !== $currency['currency_code']) {
                SystemLog::record('UPDATE', 'Master COA', 'Mata uang akun '.$locked->account_code.': '.($old ?? 'NULL').' → '.($currency['currency_code'] ?? 'NULL'));
            }
        });

        return redirect()->route('account.index')->with('success', 'Data akun ' . $account->account_code . ' berhasil diperbarui!');
    }

    private function accountCurrencyAttributes(Request $request, ?Account $account = null): array
    {
        if (! config('platform.multicurrency_enabled')) {
            return [];
        }
        $request->validate(['currency_code' => 'nullable|string|size:3']);
        $code = $request->exists('currency_code') ? ($request->input('currency_code') ?: null) : $account?->currency_code;
        if ($account && $code !== $account->currency_code && $account->journalDetails()->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['currency_code' => __('currency.account_currency_used')]);
        }
        if ($code !== null) {
            $currency = \App\Modules\Currency\Models\Currency::query()->whereKey($code)->where('active', true)->sharedLock()->first();
            if (! $currency || $code === \App\Modules\Currency\Support\BaseCurrency::code()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['currency_code' => __('currency.account_currency_invalid')]);
            }
            $controls = array_filter(array_map(fn ($key) => config('coa.'.$key), [
                'piutang_usaha', 'hutang_usaha', 'hutang_usaha_maklun', 'uang_muka_beli', 'uang_muka_jual',
                'pajak_masukan', 'pajak_keluaran', 'persediaan', 'persediaan_bahan_baku_benang',
                'persediaan_bahan_baku_kain', 'wip_produksi', 'persediaan_barang_jadi', 'akum_penyusutan',
            ]));
            if (in_array((string) ($account?->account_code ?? $request->input('account_code')), $controls, true)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['currency_code' => __('currency.account_currency_control')]);
            }
            if ($request->input('coa_type', $account?->coa_type) !== 'Cash & Bank') {
                throw \Illuminate\Validation\ValidationException::withMessages(['currency_code' => __('currency.account_currency_cash_only')]);
            }
        }

        return ['currency_code' => $code];
    }

    public function destroy($id)
    {
        $account = Account::where('account_code', $id)->first() ?? Account::findOrFail($id);

        if ($account->journalDetails()->count() > 0) {
            return redirect()->back()->with('error', 'Gagal: Akun ini memiliki riwayat transaksi jurnal dan tidak boleh dihapus.');
        }
        
        SystemLog::record('DELETE', 'Master COA', 'Menghapus akun: ' . $account->account_code . ' - ' . $account->account_name);
        $account->delete();
        return redirect()->back()->with('success', 'Akun ' . $account->account_code . ' telah dihapus secara permanen.');
    }

    public function bulkDelete(Request $request)
    {
        $ids = $request->ids;
        if (!$ids || count($ids) == 0) {
            return redirect()->back()->with('error', 'Pilih minimal satu akun untuk dihapus.');
        }

        $deletedCount = 0;
        $failedCount  = 0;

        $accounts = Account::withCount('journalDetails')->whereIn('account_code', $ids)->get();

        foreach ($accounts as $account) {
            if ($account->journal_details_count == 0) {
                $account->delete();
                $deletedCount++;
            } else {
                $failedCount++;
            }
        }

        if ($failedCount > 0) {
            SystemLog::record('DELETE', 'Master COA', "Menghapus $deletedCount akun terpilih ($failedCount akun gagal karena memiliki transaksi).");
            return redirect()->back()->with('success', "$deletedCount akun berhasil dihapus. $failedCount akun gagal dihapus karena sudah memiliki transaksi.");
        }

        SystemLog::record('DELETE', 'Master COA', "Berhasil menghapus $deletedCount akun terpilih.");
        return redirect()->back()->with('success', "Berhasil menghapus $deletedCount akun terpilih.");
    }

    // =========================================================================================
    // FITUR IMPORT MASSAL COA 
    // =========================================================================================
    public function import(Request $request)
    {
        try {
            $request->validate([
                'file_excel' => 'required|file'
            ]);

            $extension = strtolower($request->file('file_excel')->getClientOriginalExtension());
            if (!in_array($extension, ['xlsx', 'xls', 'csv'])) {
                return redirect()->back()->with('error', 'Gagal import: Format file harus berekstensi .xlsx, .xls, atau .csv');
            }

            Excel::import(new AccountImport, $request->file('file_excel'));
            
            SystemLog::record('IMPORT', 'Master COA', 'Import master akun dari file Excel berhasil.');
            
            return redirect()->back()->with('success', 'Daftar Akun (COA) berhasil di-import dan disinkronisasi ke database!');
            
        } catch (\Illuminate\Validation\ValidationException $e) {
            $errorMessage = collect($e->errors())->flatten()->implode(', ');
            return redirect()->back()->with('error', 'Validasi File Ditolak: ' . $errorMessage);
            
        } catch (\Maatwebsite\Excel\Validators\ValidationException $e) {
            $failures = $e->failures();
            $errRows = [];
            foreach ($failures as $failure) {
                $errRows[] = "Baris " . $failure->row() . " (" . implode(', ', $failure->errors()) . ")";
            }
            return redirect()->back()->with('error', 'Gagal Import, format sel Excel tidak valid pada: ' . implode(' | ', array_slice($errRows, 0, 5)));
            
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Gagal import COA: Pastikan format dan peletakan kolom sesuai template. Detail teknis: ' . $e->getMessage());
        }
    }

    public function downloadTemplate()
    {
        $rows = [
            ['TEMPLATE IMPORT DAFTAR AKUN (COA)'],
            ['Petunjuk: Jangan mengubah urutan kolom. Data dimulai dari baris ke-6.'],
            ['Kolom B: Kode, Kolom C: Nama, Kolom D: Tipe, Kolom E: Saldo, Kolom F: Laporan'],
            [''], 
            ['NO', 'KODE AKUN', 'NAMA AKUN', 'TIPE COA', 'POS SALDO', 'POS LAPORAN'],
            ['1', '11101', 'Kas Besar', 'Cash & Bank', 'DEBET', 'NERACA'],
            ['2', '11102', 'Bank BCA', 'Cash & Bank', 'DEBET', 'NERACA'],
            ['3', '88004', 'Penyesuaian Persediaan Barang', 'Biaya', 'DEBET', 'LABA RUGI'],
        ];

        $callback = function() use ($rows) {
            $file = fopen('php://output', 'w');
            foreach ($rows as $row) {
                fputcsv($file, $row);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, [
            "Content-type"        => "text/csv",
            "Content-Disposition" => "attachment; filename=template_import_akun.csv",
        ]);
    }

    // =========================================================================================
    // SETUP SALDO AWAL (OPENING BALANCE)
    // =========================================================================================
    public function openingBalanceForm()
    {
        $accounts = Account::orderBy('account_code', 'asc')->get();
        $header = app(\App\Services\OpeningBalanceService::class)->query()
            ->orderByDesc('transaction_date')->first();
        $existingDetails = [];

        if ($header) {
            $primaryKeyId = $header->journal_id ?? $header->id;
            
            $existingDetails = JournalDetail::where('journal_id', $primaryKeyId)
                ->pluck('amount', 'account_code')
                ->toArray();
        }

        $defaultDate  = date('Y-m-d', strtotime('last day of previous month'));
        $existingDate = $header ? $header->transaction_date : $defaultDate;

        return view('account.opening_balance', compact('accounts', 'header', 'existingDetails', 'existingDate'));
    }

    public function openingBalanceStore(Request $request)
    {
        $request->validate([
            'transaction_date' => 'required|date',
            'balances'         => 'required|array',
        ]);

        // FIX: multicurrency — isolate the new path from legacy float parsing.
        $hasCurrencyAccount = Account::query()->whereIn('account_code', array_keys($request->balances))
            ->whereNotNull('currency_code')->exists();
        if ($hasCurrencyAccount) {
            try {
                if (! config('platform.multicurrency_enabled')) {
                    throw new \RuntimeException('Multicurrency belum diaktifkan; saldo awal akun valas ditolak.');
                }
                DB::transaction(function () use ($request) {
                    \App\Modules\PaymentPlan\Services\LegacyFinancialFence::lock();
                    $date = \Carbon\Carbon::parse($request->transaction_date);
                    \App\Support\AccountingPeriodGuard::source([$date->toDateString()]);
                    $service = app(\App\Modules\Currency\Services\FxPostingService::class);
                    $base = $service::baseCurrency();
                    $accounts = Account::query()->whereIn('account_code', array_keys($request->balances))
                        ->sharedLock()->get()->keyBy('account_code');
                    $lines = [];
                    $rates = [];
                    foreach ($request->balances as $code => $rawAmount) {
                        $account = $accounts->get($code);
                        if (! $account) {
                            throw new \RuntimeException('Akun saldo awal tidak ditemukan: '.$code);
                        }
                        $currency = $account->currency_code ?? $base;
                        $foreign = $currency !== $base;
                        $raw = $foreign ? $request->input('amount_txn.'.$code, $rawAmount) : $rawAmount;
                        // FIX: multicurrency — string-only normalization; legacy IDR parsing stays below.
                        $amount = \App\Support\JournalAmount::normalize($raw);
                        if (\App\Modules\Currency\Support\Money::compare($amount, '0') === 0) {
                            continue;
                        }
                        if (\App\Modules\Currency\Support\Money::compare($amount, '0') < 0) {
                            throw new \RuntimeException('Nominal saldo awal harus positif.');
                        }
                        $line = ['account_code' => (string) $code, 'helper_code' => null,
                            'position' => strtoupper($account->normal_balance), 'currency_code' => $currency];
                        if ($foreign) {
                            if (! isset($rates[$currency])) {
                                $rates[$currency] = $service->resolvePostingRate($currency, $date,
                                    $request->input('exchange_rates.'.$currency), $request->input('rate_reasons.'.$currency));
                            }
                            $line['amount_txn'] = $amount;
                            $line['exchange_rate'] = $rates[$currency]['rate'];
                        } else {
                            $line['amount'] = $amount;
                        }
                        $lines[] = $line;
                    }
                    $header = app(\App\Services\OpeningBalanceService::class)->headerForDate($date->toDateString(), save: false);
                    $lines = $service::prepareOpeningLines($lines, $header->journal_type);
                    app(\App\Services\OpeningBalanceService::class)->assertReplacementCapacity($header, $lines);
                    $header->forceFill(['currency_code' => $base, 'exchange_rate' => '1.00000000'])->save();
                    JournalDetail::query()->where('journal_id', $header->getKey())->delete();
                    foreach ($lines as $line) {
                        JournalDetail::query()->create(array_merge($line, ['journal_id' => $header->getKey()]));
                    }
                    foreach ($rates as $currency => $metadata) {
                        $service->markRateUsed($metadata);
                        if ($metadata['override']) {
                            SystemLog::record('UPDATE', 'Saldo Awal', 'Override kurs '.$currency.': master '.($metadata['master_rate'] ?? '-').' → '.$metadata['rate'].'; alasan: '.$metadata['reason']);
                        }
                    }
                });
                return redirect()->route('account.index')->with('success', 'Setup Saldo Awal COA berhasil disimpan dan seimbang (Balance)!');
            } catch (\Exception $e) {
                return redirect()->back()->withInput()->with('error', 'Terjadi kesalahan saat menyimpan: '.$e->getMessage());
            }
        }

        try {
            DB::beginTransaction();

            \App\Modules\PaymentPlan\Services\LegacyFinancialFence::lock();
            $header = app(\App\Services\OpeningBalanceService::class)->headerForDate($request->transaction_date, save: false);

            if (! config('platform.multicurrency_enabled')
                && JournalDetail::query()->where('journal_id', $header->getKey())->whereNotNull('amount_txn')->exists()) {
                throw new \RuntimeException('Multicurrency belum diaktifkan; saldo awal valas yang sudah ada tidak dapat diganti.');
            }

            $primaryKeyId = $header->journal_id ?? $header->id;

            $detailsToInsert = [];
            $totalDebet  = 0;
            $totalKredit = 0;

            $accountsMap = Account::pluck('normal_balance', 'account_code')->toArray();

            foreach ($request->balances as $accCode => $rawAmount) {
                $cleanAmount = preg_replace('/[^0-9.-]/', '', $rawAmount);
                $amount      = floatval($cleanAmount);

                if ($amount != 0) {
                    if (isset($accountsMap[$accCode])) {
                        $position = strtoupper($accountsMap[$accCode]);
                    } else {
                        // PERBAIKAN: Hapus '8' dari daftar DEBET normal
                        // Sesuai RULES.md: 8 = Pendapatan Lain (Saldo Normal: KREDIT)
                        $prefix   = substr(trim($accCode), 0, 1);
                        $position = in_array($prefix, ['1', '5', '6', '9']) ? 'DEBET' : 'KREDIT';
                    }

                    if ($position == 'DEBET')  $totalDebet  += abs($amount);
                    else                       $totalKredit += abs($amount);

                    $detailsToInsert[] = [
                        'journal_id'   => $primaryKeyId,
                        'account_code' => $accCode,
                        'helper_code'  => null,
                        'position'     => $position,
                        'amount'       => abs($amount),
                        'created_at'   => now(),
                        'updated_at'   => now(),
                    ];
                }
            }

            if (round($totalDebet, 2) != round($totalKredit, 2)) {
                DB::rollBack();
                $selisih = abs($totalDebet - $totalKredit);
                return redirect()->back()->withInput()->with('error', 
                    'GAGAL: Total Saldo Awal tidak seimbang! Total Debet: Rp ' . number_format($totalDebet, 2, ',', '.') . 
                    ' | Total Kredit: Rp ' . number_format($totalKredit, 2, ',', '.') . 
                    ' (Ada selisih Rp ' . number_format($selisih, 2, ',', '.') . ')'
                );
            }

            app(\App\Services\OpeningBalanceService::class)->assertReplacementCapacity($header, $detailsToInsert);
            $header->save();
            JournalDetail::where('journal_id', $primaryKeyId)->delete();
            if (!empty($detailsToInsert)) {
                JournalDetail::insert($detailsToInsert);
            }

            DB::commit();
            SystemLog::record('CREATE', 'Saldo Awal', 'Setup saldo awal COA berhasil disimpan dan seimbang.');
            return redirect()->route('account.index')->with('success', 'Setup Saldo Awal COA berhasil disimpan dan seimbang (Balance)!');

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withInput()->with('error', 'Terjadi kesalahan saat menyimpan: ' . $e->getMessage());
        }
    }

    public function importOpeningBalance(Request $request)
    {
        $request->validate(['file' => 'required|file', 'tanggal_saldo' => 'required|date']);

        $file = $request->file('file');
        $handle = fopen($file->getPathname(), "r");
        if (!$handle) return back()->with('error', 'Gagal membaca file CSV.');

        fgets($handle); // skip header
        $detailsToInsert = [];
        $totalDebet = 0;
        $totalKredit = 0;
        $now = now();
        $tanggal = $request->tanggal_saldo;
        $skippedAccounts = [];

        // FIX: Menghapus eksekusi ALTER TABLE di level controller karena memicu implicit commit
        // dan dapat menyebabkan database lock pada lingkungan production.

        DB::beginTransaction();
        try {
            \App\Modules\PaymentPlan\Services\LegacyFinancialFence::lock();
            $header = app(\App\Services\OpeningBalanceService::class)->headerForDate($tanggal, save: false);
            if (! config('platform.multicurrency_enabled')
                && JournalDetail::query()->where('journal_id', $header->getKey())->whereNotNull('amount_txn')->exists()) {
                fclose($handle);
                throw new \RuntimeException('Multicurrency belum diaktifkan; saldo awal valas yang sudah ada tidak dapat diganti.');
            }
            $primaryKeyId = $header->getKey();
            $existingAccounts = Account::pluck('account_code')->toArray();
            $accountMapping = ['1133' => '11307'];

            $rowNumber = 1;
            $creditRows = [];
            while (($rawLine = fgets($handle)) !== false) {
                ++$rowNumber;
                if (trim($rawLine) === '') continue;
                $delimiter = str_contains($rawLine, ';') ? ';' : ',';
                $r = str_getcsv($rawLine, $delimiter, '"', '\\');
                if (count($r) < 3) continue;

                $kodeAkun = trim($r[0]);
                if (array_key_exists($kodeAkun, $accountMapping)) {
                    $kodeAkun = $accountMapping[$kodeAkun];
                }

                // FIX: multicurrency — reject the entire import before committing any replacement.
                if (Account::query()->where('account_code', $kodeAkun)->whereNotNull('currency_code')->exists()) {
                    fclose($handle);
                    throw new \RuntimeException('Akun valas: gunakan form saldo awal.');
                }

                                // FIX: DRY — gunakan NumberParser helper
                $debet  = NumberParser::parseDecimal($r[2] ?? '0');
                $kredit = NumberParser::parseDecimal($r[3] ?? '0');
                if (empty($kodeAkun) || ($debet == 0 && $kredit == 0)) continue;

                if (!in_array($kodeAkun, $existingAccounts)) {
                    $skippedAccounts[] = $kodeAkun;
                    continue;
                }

                // Accounting-style: nilai negatif (ditandai kurung di CSV) dialihkan
                // ke kolom sebaliknya agar selalu positif & seimbang.
                if ($debet != 0) {
                    if ($debet < 0) {
                        // Pindahkan ke kredit lalu nolkan agar tidak diproses ulang (double insert)
                        $kredit += abs($debet);
                        $debet = 0;
                    } else {
                        $detailsToInsert[] = ['journal_id' => $primaryKeyId, 'account_code' => $kodeAkun, 'helper_code' => null, 'position' => 'DEBET',  'amount' => $debet,  'created_at' => $now, 'updated_at' => $now];
                        $totalDebet += $debet;
                        $debet = 0;
                    }
                }
                if ($kredit != 0) {
                    if ($kredit < 0) {
                        $debet += abs($kredit);
                        $kredit = 0;
                    } else {
                        $detailsToInsert[] = ['journal_id' => $primaryKeyId, 'account_code' => $kodeAkun, 'helper_code' => null, 'position' => 'KREDIT', 'amount' => $kredit, 'created_at' => $now, 'updated_at' => $now];
                        $creditRows[] = ['account_code' => $kodeAkun, 'position' => 'KREDIT', 'amount' => number_format($kredit, 2, '.', ''), 'source' => 'baris '.$rowNumber];
                        $totalKredit += $kredit;
                        $kredit = 0;
                    }
                }
                // Sisa debet yang dihasilkan dari pengalihan kredit negatif
                if ($debet != 0) {
                    $detailsToInsert[] = ['journal_id' => $primaryKeyId, 'account_code' => $kodeAkun, 'helper_code' => null, 'position' => 'DEBET',  'amount' => $debet,  'created_at' => $now, 'updated_at' => $now];
                    $totalDebet += $debet;
                }
            }
            fclose($handle);

            if (empty($detailsToInsert) && empty($skippedAccounts)) {
                DB::rollBack();
                return back()->with('error', 'Tidak ada data valid. Pastikan format CSV sudah benar.');
            }

            // FIX #5: Validasi balance SEBELUM commit — sebelumnya commit dulu baru cek
            // FIX: gunakan toleransi pembulatan (bccomp 2 desimal) karena operasi float
            // pada nominal miliaran dapat menghasilkan selisih 1-2 sen artifisial.
            if (bccomp((string) round($totalDebet, 2), (string) round($totalKredit, 2), 2) !== 0
                && abs($totalDebet - $totalKredit) >= 0.01) {
                DB::rollBack();
                $selisih = abs($totalDebet - $totalKredit);
                return back()->with('error',
                    'GAGAL: Saldo tidak seimbang! Debet: Rp ' . number_format($totalDebet, 2, ',', '.') .
                    ' | Kredit: Rp ' . number_format($totalKredit, 2, ',', '.') .
                    ' | Selisih: Rp ' . number_format($selisih, 2, ',', '.')
                );
            }

            $errors = \App\Modules\PaymentPlan\Services\LegacyFinancialFence::futureBankCreditRows([
                ['date' => $tanggal, 'lines' => $creditRows],
            ]);
            if ($errors) throw new \RuntimeException('future_protected_bank_credit: '.implode(', ', $errors));
            app(\App\Services\OpeningBalanceService::class)->assertReplacementCapacity($header, $detailsToInsert);
            $header->save();
            JournalDetail::where('journal_id', $primaryKeyId)->delete();
            foreach (array_chunk($detailsToInsert, 200) as $chunk) {
                JournalDetail::insert($chunk);
            }

            DB::commit();

            SystemLog::record('IMPORT', 'Saldo Awal', 'Import saldo awal dari file CSV berhasil.');

            $status = 'success';
            $pesan = "Setup Saldo Awal BERHASIL DAN SEIMBANG (Total: Rp " . number_format($totalDebet, 2, ',', '.') . "). ";
            if (!empty($skippedAccounts)) {
                $status = 'warning';
                $pesan .= "Akun tidak terdaftar di Master (ditolak): " . implode(', ', $skippedAccounts);
            }
            return back()->with($status, $pesan);

        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Terjadi kesalahan sistem: ' . $e->getMessage());
        }
    }

    public function downloadTemplateOpeningBalance()
    {
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="template_saldo_awal.csv"',
        ];

        $callback = function() {
            $file = fopen('php://output', 'w');
            
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));
            
            fputcsv($file, ['KODE AKUN', 'NAMA AKUN', 'DEBET', 'KREDIT'], ';');
            fputcsv($file, [config('coa.piutang_usaha'), 'Piutang Usaha', '50000000', '0'], ';');
            fputcsv($file, [config('coa.hutang_usaha'), 'Hutang Dagang', '0', '50000000'], ';');
            
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }
}