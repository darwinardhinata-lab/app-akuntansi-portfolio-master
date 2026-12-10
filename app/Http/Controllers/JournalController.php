<?php

namespace App\Http\Controllers;

use App\Exports\JournalExport;
use App\Jobs\SyncDashboardToTempJob;
use App\Models\Account;
use App\Models\Asset;
use App\Models\HelperCode;
use App\Models\JournalDetail;
use App\Models\JournalHeader;
use App\Models\SystemLog;
use App\Services\JournalCsvImportService;
use App\Support\GrnProtection;
use App\Support\JournalAmount;
use App\Support\JournalBalanceValidator;
use App\Support\JournalDocumentLinkResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

class JournalController extends Controller
{
    protected $journalCsvImportService;

    public function __construct(JournalCsvImportService $journalCsvImportService)
    {
        $this->journalCsvImportService = $journalCsvImportService;
    }

    public function index(Request $request)
    {
        $accountCodes = \App\Support\AccountFilter::codes($request);
        $accounts = Account::with('translations')->orderBy('account_code')->get();
        $perPage = $request->get('per_page', 50);
        $search = $request->get('search');
        $startDate = $request->get('start_date');
        $endDate = $request->get('end_date');

        $query = JournalHeader::with(['details.account.translations']);
        if ($accountCodes) {
            $query->whereHas('details', fn ($detail) => $detail->whereIn('account_code', $accountCodes));
        }
        if (config('libretranslate.enabled')) {
            $query->with('noteTranslations');
        }

        if (! empty($startDate)) {
            $query->whereDate('transaction_date', '>=', $startDate);
        }
        if (! empty($endDate)) {
            $query->whereDate('transaction_date', '<=', $endDate);
        }

        if (! empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('evidence_number', 'like', '%'.$search.'%')
                    ->orWhere('notes', 'like', '%'.$search.'%')
                    ->orWhereHas('details', function ($qDet) use ($search) {
                        $qDet->where('account_code', 'like', '%'.$search.'%')
                            ->orWhereHas('account', function ($qAcc) use ($search) {
                                $qAcc->where('account_name', 'like', '%'.$search.'%');
                            });
                    });
            });
        }

        $journals = $query->orderBy('transaction_date', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate($perPage)
            ->appends([
                'per_page' => $perPage,
                'search' => $search,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'account_codes' => $accountCodes,
            ]);

        JournalDocumentLinkResolver::attach($journals->getCollection());
        $descriptions = app(\App\Services\PaymentPrintTranslations::class)->forDisplay($journals->pluck('notes'));

        return view('journal.index', compact('journals', 'perPage', 'search', 'startDate', 'endDate', 'accounts', 'accountCodes', 'descriptions'));
    }

    public function create()
    {
        $accounts = Account::with('translations')->orderBy('account_code', 'asc')->get();
        $helpers = HelperCode::orderBy('helper_code', 'asc')->get();

        return view('journal.create', compact('accounts', 'helpers'));
    }

    public function store(Request $request)
    {
        // Cabang valas tidak melewati normalisasi amount legacy (nominalnya amount_txn).
        if ($request->filled('currency_code') && config('platform.multicurrency_enabled')
            && $request->input('currency_code') !== \App\Modules\Currency\Services\FxPostingService::baseCurrency()) {
            return $this->storeForeignJournal($request);
        }
        $this->normalizeJournalAmounts($request);

        $request->validate([
            'transaction_date' => 'required|date',
            'source_doc_no' => 'nullable|string|max:150',
            'description' => 'required|string|max:255',
            'details' => 'required|array|min:2',
            'details.*.account_code' => 'required|string',
            'details.*.position' => 'required|in:DEBET,KREDIT',
            'details.*.amount' => 'required|numeric|decimal:0,2|min:0.01',
            'details.*.helper_code' => 'nullable|string',
        ]);

        // FIX 5: Tambahkan validasi perlindungan Balance Jurnal dari serangan Bypass
        if (! JournalBalanceValidator::isBalanced($request->details)) {
            $selisih = JournalBalanceValidator::getDifference($request->details);

            return redirect()->back()->withInput()->with('error', 'Gagal: Total Debet dan Kredit pada jurnal tidak seimbang (Unbalanced). Selisih: Rp '.JournalAmount::formatIndonesian($selisih));
        }

        try {
            DB::beginTransaction();
            \App\Modules\PaymentPlan\Services\LegacyFinancialFence::lock();
            \App\Modules\PaymentPlan\Services\LegacyFinancialFence::assertBankCreditDate($request->transaction_date, $request->details);
            \App\Modules\PaymentPlan\Services\LegacyFinancialFence::assertBankCapacity($request->details);
            $journal = \App\Support\PostingService::post([
                'transaction_date' => $request->transaction_date,
                'source_doc_no' => $request->input('source_doc_no', $request->input('evidence_number')),
                'notes' => $request->description,
                'journal_type' => 'MANUAL',
            ], collect($request->details)->map(fn (array $detail) => [
                'account_code' => $detail['account_code'],
                'helper_code' => $detail['helper_code'] ?? null,
                'position' => $detail['position'],
                'amount' => $detail['amount'],
                'created_at' => now(),
                'updated_at' => now(),
            ])->all());

            // Keep asset creation in the same outer transaction and use persisted line IDs.
            foreach ($journal->details()->orderBy('id')->get() as $savedDetail) {
                $detail = $savedDetail;
                if (isset($detail['amount']) && $detail['amount'] != 0) {
                    // DETEKSI AKUN ASET TETAP: Hanya akun kode 12000
                    $isFixedAsset = $detail['account_code'] === config('coa.aset_tetap');
                    if ($detail['position'] === 'DEBET' && $isFixedAsset) {
                        Asset::updateOrCreate(
                            ['journal_detail_id' => $savedDetail->getKey()],
                            [
                                'asset_code' => 'AST-'.$savedDetail->getKey().'-'.date('Ymd', strtotime($request->transaction_date)),
                                'asset_name' => $request->description,
                                'purchase_date' => $request->transaction_date,
                                'purchase_price' => $detail['amount'],
                                'useful_life_months' => 0,
                            ]
                        );
                    }
                }
            }

            DB::commit();
            SystemLog::record('CREATE', 'Jurnal Umum', 'Menambahkan transaksi jurnal: '.$journal->evidence_number);

            return redirect()->route('jurnal.index')->with('success', 'Transaksi Jurnal berhasil disimpan!');

        } catch (\Exception $e) {
            DB::rollBack();

            return redirect()->back()->with('error', 'Gagal menyimpan: '.$e->getMessage());
        }
    }

    public function edit($id)
    {
        $journal = JournalHeader::with('details')->findOrFail($id);
        if ($this->hasForeignCurrencySnapshot($journal)) {
            return redirect()->route('jurnal.index')->with('error', 'Jurnal valas tidak dapat diedit; hapus lalu buat ulang.');
        }
        try {
            \App\Support\SourceJournalProtection::check($journal);
        } catch (\RuntimeException $e) {
            return redirect()->route('jurnal.index')->with('error', $e->getMessage());
        }
        $accounts = Account::with('translations')->orderBy('account_code', 'asc')->get();
        $helpers = HelperCode::orderBy('helper_code', 'asc')->get();

        return view('journal.edit', compact('journal', 'accounts', 'helpers'));
    }

    private function hasForeignCurrencySnapshot(JournalHeader $journal): bool
    {
        // Legacy databases do not have FX columns until the currency migration runs.
        if (array_key_exists('exchange_rate', $journal->getAttributes())
            && \App\Modules\Currency\Support\Money::compare((string) $journal->exchange_rate, '1') !== 0) {
            return true;
        }

        return Schema::hasColumn('journal_details', 'amount_txn')
            && $journal->details()->whereNotNull('amount_txn')->exists();
    }

    public function update(Request $request, $id)
    {
        $existing = JournalHeader::query()->findOrFail($id);
        if ($this->hasForeignCurrencySnapshot($existing)
            || (config('platform.multicurrency_enabled') && $request->filled('currency_code')
                && $request->input('currency_code') !== \App\Modules\Currency\Services\FxPostingService::baseCurrency())) {
            return redirect()->back()->with('error', 'Jurnal valas tidak dapat diedit; hapus lalu buat ulang.');
        }
        $this->normalizeJournalAmounts($request);

        $request->validate([
            'transaction_date' => 'required|date',
            'source_doc_no' => 'nullable|string|max:150',
            'description' => 'required|string|max:255',
            'details' => 'required|array|min:2',
            'details.*.account_code' => 'required|string',
            'details.*.position' => 'required|in:DEBET,KREDIT',
            'details.*.amount' => 'required|numeric|decimal:0,2|min:0.01',
            'details.*.helper_code' => 'nullable|string',
        ]);

        if (! JournalBalanceValidator::isBalanced($request->details)) {
            $selisih = JournalBalanceValidator::getDifference($request->details);

            return redirect()->back()->withInput()->with('error', 'Gagal: Total Debet dan Kredit pada perubahan jurnal tidak seimbang. Selisih: Rp '.JournalAmount::formatIndonesian($selisih));
        }

        try {
            DB::beginTransaction();
            \App\Modules\PaymentPlan\Services\LegacyFinancialFence::lock();
            $journal = JournalHeader::lockForUpdate()->findOrFail($id);
            if ($this->hasForeignCurrencySnapshot($journal)) {
                throw new \RuntimeException('Jurnal valas tidak dapat diedit; hapus lalu buat ulang.');
            }
            \App\Support\SourceJournalProtection::check($journal);

            $date = $request->transaction_date;
            \App\Modules\PaymentPlan\Services\LegacyFinancialFence::assertBankCreditDate($date, $request->details);
            if (\App\Modules\PaymentPlan\Services\LegacyFinancialFence::bankCapacityEnabled()) {
                $date = \Illuminate\Support\Carbon::parse($date)->toDateTimeString();
                $today = now('Asia/Jakarta')->toDateString();
                $removed = \App\Modules\PaymentPlan\Services\LegacyFinancialFence::removedBankLines($journal, $today);
                $added = substr($date, 0, 10) <= $today ? $request->details : [];
                \App\Modules\PaymentPlan\Services\LegacyFinancialFence::assertBankCapacity(array_merge($removed, $added));
            }

            $journal->update([
                'transaction_date' => $date,
                'source_doc_no' => $request->input('source_doc_no', $request->input('evidence_number')),
                'notes' => $request->description,
            ]);

            // Hapus aset tetap lama yang terkait detail jurnal ini sebelum detail di-recreate
            $oldDetailIds = $journal->details()->pluck('id')->toArray();
            if (! empty($oldDetailIds)) {
                Asset::whereIn('journal_detail_id', $oldDetailIds)->delete();
            }

            $journal->details()->delete();

            // Re-create detail dan auto-detect aset tetap (akun 12000 DEBET)
            foreach ($request->details as $detail) {
                if (isset($detail['amount']) && $detail['amount'] != 0) {
                    $savedDetail = JournalDetail::create([
                        'journal_id' => $id,
                        'account_code' => $detail['account_code'],
                        'helper_code' => $detail['helper_code'] ?? null,
                        'position' => $detail['position'],
                        'amount' => $detail['amount'],
                    ]);

                    // DETEKSI AKUN ASET TETAP: Re-create aset jika akun 12000 DEBET
                    if ($detail['position'] === 'DEBET' && $detail['account_code'] === config('coa.aset_tetap')) {
                        Asset::updateOrCreate(
                            ['journal_detail_id' => $savedDetail->getKey()],
                            [
                                'asset_code' => 'AST-'.$savedDetail->getKey().'-'.date('Ymd', strtotime($request->transaction_date)),
                                'asset_name' => $request->description,
                                'purchase_date' => $request->transaction_date,
                                'purchase_price' => $detail['amount'],
                                'useful_life_months' => 0,
                            ]
                        );
                    }
                }
            }

            DB::commit();
            SystemLog::record('UPDATE', 'Jurnal Umum', 'Mengubah transaksi jurnal: '.($journal->evidence_number ?? $id));

            return redirect()->route('jurnal.index')->with('success', 'Perubahan jurnal berhasil disimpan!');

        } catch (\Exception $e) {
            DB::rollBack();

            return redirect()->back()->with('error', 'Gagal update: '.$e->getMessage());
        }
    }

    private function storeForeignJournal(Request $request)
    {
        $data = $request->validate([
            'transaction_date' => 'required|date_format:Y-m-d',
            'source_doc_no' => 'nullable|string|max:150',
            'description' => 'required|string|max:255',
            'currency_code' => 'required|string|size:3',
            'exchange_rate' => 'nullable|string|max:30',
            'rate_reason' => 'nullable|string|max:1000',
            'details' => 'required|array|min:2',
            'details.*.account_code' => 'required|string|exists:accounts,account_code',
            'details.*.position' => 'required|in:DEBET,KREDIT',
            'details.*.amount_txn' => 'required|string',
            'details.*.helper_code' => 'nullable|string',
        ]);
        try {
            DB::transaction(function () use ($data) {
                \App\Modules\PaymentPlan\Services\LegacyFinancialFence::lock();
                $service = app(\App\Modules\Currency\Services\FxPostingService::class);
                $date = \Carbon\Carbon::parse($data['transaction_date']);
                $metadata = $service->resolvePostingRate($data['currency_code'], $date,
                    $data['exchange_rate'] ?? null, $data['rate_reason'] ?? null);
                $lines = $data['details'];
                foreach ($lines as &$line) {
                    $line['amount_txn'] = JournalAmount::normalize($line['amount_txn']);
                }
                unset($line);
                $prepared = $service::prepareManualJournal($lines, $data['currency_code'], $metadata['rate'], $date);
                $lines = $prepared['lines'];
                \App\Modules\PaymentPlan\Services\LegacyFinancialFence::assertBankCreditDate($data['transaction_date'], $lines);
                \App\Support\AccountingPeriodGuard::source([$data['transaction_date']]);
                if ($data['transaction_date'] <= now('Asia/Jakarta')->toDateString()) {
                    \App\Modules\PaymentPlan\Services\LegacyFinancialFence::assertBankCapacity($lines);
                }
                $journal = JournalHeader::query()->create([
                    'transaction_date' => $data['transaction_date'], 'source_doc_no' => $data['source_doc_no'] ?? null,
                    'notes' => $data['description'], 'journal_type' => 'MANUAL',
                    'currency_code' => $data['currency_code'], 'exchange_rate' => $metadata['rate'],
                ]);
                foreach ($lines as $line) {
                    JournalDetail::query()->create(array_merge($line, ['journal_id' => $journal->getKey()]));
                }
                $service->markRateUsed($metadata);
                if ($metadata['override']) {
                    SystemLog::record('UPDATE', 'Jurnal Umum', 'Override kurs '.$data['currency_code'].': master '.($metadata['master_rate'] ?? 'tidak tersedia').' → '.$metadata['rate'].'; alasan: '.$metadata['reason']);
                }
                SystemLog::record('CREATE', 'Jurnal Umum', 'Menambahkan transaksi jurnal: '.$journal->evidence_number);
            });
        } catch (\RuntimeException|\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['currency_code' => $exception->getMessage()]);
        }

        return redirect()->route('jurnal.index')->with('success', 'Transaksi Jurnal berhasil disimpan!');
    }

    /**
     * Normalize the Indonesian currency input before Laravel's numeric validation.
     */
    private function normalizeJournalAmounts(Request $request): void
    {
        $details = $request->input('details', []);
        $errors = [];

        foreach ($details as $index => $detail) {
            try {
                $details[$index]['amount'] = JournalAmount::normalize($detail['amount'] ?? null);
            } catch (\InvalidArgumentException $exception) {
                $errors["details.$index.amount"] = $exception->getMessage();
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $request->merge(['details' => $details]);
    }

    public function destroy($id)
    {
        try {
            DB::beginTransaction();
            \App\Modules\PaymentPlan\Services\LegacyFinancialFence::lock();
            $journal = JournalHeader::lockForUpdate()->findOrFail($id);
            \App\Support\SourceJournalProtection::check($journal);

            if (config('payment_plan_v33.bank_workflow', false)
                && config('payment_plan_v33.erp_bank_balance', false)
                && substr((string) $journal->transaction_date, 0, 10) <= now('Asia/Jakarta')->toDateString()) {
                // Deleting a journal removes its signed contribution from the current bank ledger.
                $removedLines = $journal->details()->get(['account_code', 'position', 'amount'])
                    ->map(static function (JournalDetail $line): array {
                        return [
                            'account_code' => $line->account_code,
                            'position' => match ($line->position) {
                                'DEBET' => 'KREDIT',
                                'KREDIT' => 'DEBET',
                                default => throw new \App\Modules\PaymentPlan\Domain\RuleViolation('invalid_bank_ledger', 409),
                            },
                            'amount' => (string) $line->amount,
                        ];
                    })->all();

                \App\Modules\PaymentPlan\Services\LegacyFinancialFence::assertBankCapacity($removedLines);
            }

            // Hapus aset tetap yang terhubung ke detail jurnal ini sebelum detail dihapus
            $detailIds = $journal->details()->pluck('id')->toArray();
            if (! empty($detailIds)) {
                Asset::whereIn('journal_detail_id', $detailIds)->delete();
            }

            $journal->details()->delete();
            $journal->delete();
            DB::commit();
            SystemLog::record('DELETE', 'Jurnal Umum', 'Menghapus transaksi jurnal: '.($journal->evidence_number ?? $id));

            return redirect()->back()->with('success', 'Transaksi Jurnal berhasil dihapus!');
        } catch (\Exception $e) {
            DB::rollBack();

            return redirect()->back()->with('error', 'Gagal menghapus: '.$e->getMessage());
        }
    }

    public function massDestroy(Request $request)
    {
        $ids = $request->input('ids');

        if (empty($ids) || ! is_array($ids)) {
            return redirect()->back()->with('error', 'Pilih minimal satu transaksi jurnal yang ingin dihapus.');
        }

        try {
            DB::beginTransaction();
            \App\Modules\PaymentPlan\Services\LegacyFinancialFence::lock();
            $journals = JournalHeader::whereIn('journal_id', $ids)->lockForUpdate()->get();
            foreach ($journals as $journal) {
                \App\Support\SourceJournalProtection::check($journal);
            }

            $journalIds = $journals->pluck('journal_id')->toArray();
            GrnProtection::journals($journalIds);

            if (config('payment_plan_v33.bank_workflow', false) && config('payment_plan_v33.erp_bank_balance', false)) {
                $today = now('Asia/Jakarta')->toDateString();
                $projectedIds = $journals->filter(fn (JournalHeader $journal) =>
                    substr((string) $journal->transaction_date, 0, 10) <= $today)->modelKeys();
                $removed = JournalDetail::whereIn('journal_id', $projectedIds)->get(['account_code', 'position', 'amount'])
                    ->map(static fn (JournalDetail $line) => [
                        'account_code' => $line->account_code,
                        'position' => match ($line->position) {
                            'DEBET' => 'KREDIT',
                            'KREDIT' => 'DEBET',
                            default => throw new \App\Modules\PaymentPlan\Domain\RuleViolation('invalid_bank_ledger', 409),
                        },
                        'amount' => (string) $line->amount,
                    ])->all();
                \App\Modules\PaymentPlan\Services\LegacyFinancialFence::assertBankCapacity($removed);
            }

            if (! empty($journalIds)) {
                // Hapus aset tetap yang terhubung ke detail jurnal yang akan dihapus
                $detailIds = JournalDetail::whereIn('journal_id', $journalIds)->pluck('id')->toArray();
                if (! empty($detailIds)) {
                    Asset::whereIn('journal_detail_id', $detailIds)->delete();
                }

                JournalDetail::whereIn('journal_id', $journalIds)->delete();
                JournalHeader::whereIn('journal_id', $journalIds)->delete();
            }

            $deletedCount = count($journalIds);

            DB::commit();
            SystemLog::record('DELETE', 'Jurnal Umum', 'Menghapus '.$deletedCount.' transaksi jurnal secara massal.');

            return redirect()->back()->with('success', $deletedCount.' transaksi jurnal berhasil dihapus secara massal!');
        } catch (\Exception $e) {
            DB::rollBack();

            return redirect()->back()->with('error', 'Gagal melakukan hapus massal: '.$e->getMessage());
        }
    }

    public function import(Request $request)
    {
        if (function_exists('ini_set')) {
            @ini_set('max_execution_time', 3600);
            @ini_set('memory_limit', '1024M');
        }
        DB::disableQueryLog();

        // 1. TANGKAP SILENT ERROR JIKA UKURAN FILE TERLALU BESAR UNTUK SERVER
        if (! $request->hasFile('file_excel') || ! $request->file('file_excel')->isValid()) {
            return redirect()->back()->with('error', 'GAGAL UPLOAD: File kosong atau ukuran melebihi batas maksimal server. Jika data terlalu besar, pisahkan/pecah file CSV menjadi 2 bagian lalu upload berurutan.');
        }

        // Panggil Service untuk pemrosesan bisnis yang kompleks
        $result = $this->journalCsvImportService->import($request->file('file_excel'));

        if ($result['status'] === 'success') {
            return redirect()->back()->with('success', $result['message']);
        } else {
            return redirect()->back()->with('error', $result['message']);
        }
    }

    public function downloadTemplate()
    {
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="Template_Jurnal.csv"',
        ];

        $callback = function () {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));

            fputcsv($file, ['Tanggal', 'No Jurnal', 'No Bukti', 'Deskripsi', 'Total Debet', 'Total Kredit', 'Nilai Debet', 'Nilai Kredit', 'Akun'], ',');
            fputcsv($file, ['20 May 2026', 'GJ-1424034', 'INV-001151700', 'TOTAL', '142.000,00', '142.000,00', '42.000,00', '0,00', '5-5000 - Harga Pokok Penjualan'], ',');
            fputcsv($file, ['20 May 2026', 'GJ-1424034', 'INV-001151700', 'TOTAL', '142.000,00', '142.000,00', '0,00', '42.000,00', '1-1200 - Persediaan Barang'], ',');

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function dispatchSyncJob()
    {
        SyncDashboardToTempJob::dispatch();

        return response()->json([
            'status' => 'success',
            'message' => 'Proses sinkronisasi berhasil dijalankan di background.',
        ]);
    }

    public function getJournalDetailsAjax(Request $request)
    {
        $journalId = $request->get('journal_id');
        if (! $journalId) {
            return response()->json(['status' => 'error', 'message' => 'ID jurnal tidak valid.']);
        }

        $journals = \App\Support\ProtectedJournalQuery::table('journal_details')
            ->join('journal_headers', 'journal_details.journal_id', '=', 'journal_headers.journal_id')
            ->leftJoin('accounts', 'journal_details.account_code', '=', 'accounts.account_code')
            ->where('journal_headers.journal_id', $journalId)
            ->select(
                'journal_headers.transaction_date',
                'journal_headers.notes as header_desc',
                'accounts.account_code',
                'accounts.account_name',
                'journal_details.position',
                'journal_details.amount'
            )
            ->orderBy('journal_details.id', 'asc')
            ->get();

        if ($journals->isEmpty()) {
            return response()->json(['status' => 'error', 'message' => 'Detail Jurnal tidak ditemukan.']);
        }

        $names = Account::with('translations')->whereIn('account_code', $journals->pluck('account_code'))->get()->keyBy('account_code');
        foreach ($journals as $row) {
            $row->account_name = $names->get($row->account_code)?->translatedName() ?? $row->account_name;
        }
        $header = JournalHeader::find($journalId);
        JournalDocumentLinkResolver::attach(collect([$header]));
        $descriptions = app(\App\Services\PaymentPrintTranslations::class)->forDisplay([$header?->notes]);
        $html = view('journal.partials.ajax_detail', compact('journals', 'header', 'descriptions'))->render();

        return response()->json([
            'status' => 'success',
            'html' => $html,
        ]);
    }

    public function export(Request $request)
    {
        $startDate = $request->get('start_date');
        $endDate = $request->get('end_date');
        $search = $request->get('search');

        $filename = 'Jurnal_Umum_'.date('Ymd_His').'.xlsx';

        return Excel::download(new JournalExport($startDate, $endDate, $search, \App\Support\AccountFilter::codes($request)), $filename);
    }
}
