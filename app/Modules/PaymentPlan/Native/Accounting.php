<?php

namespace App\Modules\PaymentPlan\Native;

use App\Models\JournalHeader;
use App\Models\PaymentCategory;
use App\Models\PaymentPlan;
use App\Modules\PaymentPlan\Domain\RuleViolation;
use App\Modules\PaymentPlan\Services\LegacyFinancialFence;
use App\Modules\PaymentPlan\Services\SettlementExpenseAccount;
use App\Support\AccountingPeriodGuard;
use App\Support\PaymentFundingAccount;
use App\Support\PostingService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class Accounting
{
    public function __construct(private readonly Workflow $workflow) {}

    public static function enabled(): bool
    {
        return (bool) config('payment_plan_erp.accounting_enabled');
    }

    public static function controlsEnabled(): bool
    {
        return self::enabled() && config('platform.posting_intents_enabled')
            && AccountingPeriodGuard::enabled() && !config('payment_plan_v33.posting');
    }

    public function canConfirmActor(object $batch, object $row, array $actor): bool
    {
        return $this->workflow->canMake($actor)
            && !in_array((int) $actor['id'], [(int) $row->requester_id, (int) $row->request_director_id,
                (int) $batch->director_id, (int) $batch->authorizer_id], true);
    }

    public function canPostActor(object $batch, object $row, object $paid, array $actor): bool
    {
        return in_array(Workflow::ACCOUNTANT, $actor['roles'], true)
            && !in_array((int) $actor['id'], [(int) $row->requester_id, (int) $row->request_director_id,
                (int) $batch->maker_id, (int) $batch->director_id, (int) $batch->authorizer_id, (int) $paid->confirmed_by], true);
    }

    public function approveBasis(PaymentPlan $payment, string $funding, ?string $expense): array
    {
        $categoryIds = config('payment_plan_erp.direct_expense_category_ids', []);
        if ($funding !== Workflow::BATCH_BANK || ! $expense || $payment->ref_po_number || $payment->ref_bill_number
            || ! PaymentCategory::active()->whereIn('id', $categoryIds)->where('name', $payment->kategori_payment)->exists()) {
            throw ValidationException::withMessages(['expense_coa' => 'Pilot hanya untuk beban langsung pada kategori yang ditetapkan Finance, Mandiri IDR 3, tanpa tautan PO atau tagihan AP.']);
        }

        return ['expense' => $this->expense($expense), 'funding' => $funding];
    }

    public function confirm(int $batch, int $payment, array $actor, array $input, UploadedFile $proof): void
    {
        $this->requireControls();
        abort_unless($this->workflow->canMake($actor), 403);
        $amount = bcadd($input['amount'], '0', 2);
        $reference = Str::upper(trim($input['bank_reference']));
        $digest = hash_file('sha256', $proof->getPathname());
        abort_unless(is_string($digest) && $reference !== '', 422);
        $extension = match ($proof->getMimeType()) {
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => abort(422, 'Jenis bukti pembayaran tidak didukung.'),
        };
        $path = $proof->storeAs('erp-bank-proof', Str::uuid().'.'.$extension, 'local');
        abort_unless(is_string($path), 503, 'Bukti pembayaran gagal disimpan.');

        try {
            $used = DB::transaction(function () use ($batch, $payment, $actor, $input, $amount, $reference, $path, $digest) {
                [$record, $row, $source, $snapshot] = $this->context($batch, $payment, $actor);
                abort_unless($this->canConfirmActor($record, $row, $actor), 403);
                $existing = $this->confirmation($payment, $actor);
                if ($existing) {
                    abort_unless($existing->bank_reference === $reference && $existing->paid_date === $input['paid_date']
                        && bccomp((string) $existing->amount, $amount, 2) === 0 && hash_equals($existing->proof_hash, $digest), 409);
                    return false;
                }
                abort_unless((int) $input['version'] === 0 && $source->status_payment === 'PENGAJUAN'
                    && bccomp($snapshot['amount'], $amount, 2) === 0
                    && $input['paid_date'] >= $record->business_date
                    && $input['paid_date'] <= now('Asia/Jakarta')->toDateString(), 409, 'Tanggal, versi, atau nominal tidak cocok dengan batch.');
                DB::table('erp_payment_confirmations')->insert([
                    'payment_id' => $payment, 'company_id' => $actor['company'], 'confirmed_by' => $actor['id'],
                    'bank_reference' => $reference, 'paid_date' => $input['paid_date'], 'amount' => $amount,
                    'proof_path' => $path, 'proof_hash' => $digest, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $source->update(['status_payment' => 'PAID', 'tgl_transaksi' => $input['paid_date'], 'nominal_aktual' => $amount]);

                return true;
            }, 3);
        } catch (Throwable $error) {
            Storage::disk('local')->delete($path);
            if ($error instanceof UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['bank_reference' => 'Referensi pembayaran sudah tercatat.']);
            }
            throw $error;
        }

        if (! $used) {
            Storage::disk('local')->delete($path);
        }
    }

    public function preview(int $batch, int $payment, array $actor): array
    {
        $this->requireAccountant($actor);

        return DB::transaction(function () use ($batch, $payment, $actor) {
            [$record, $row, $source, $snapshot] = $this->context($batch, $payment, $actor);
            $paid = $this->forPosting($record, $row, $payment, $actor);
            abort_unless($source->status_payment === 'PAID' && $paid->journal_id === null, 409);
            $this->assertProof($paid);

            return ['paid' => $paid, 'snapshot' => $snapshot, 'token' => $this->token($paid, $snapshot, $actor)];
        }, 3);
    }

    public function post(int $batch, int $payment, array $actor, int $version, string $token): string
    {
        $this->requireAccountant($actor);
        return DB::transaction(function () use ($batch, $payment, $actor, $version, $token) {
            LegacyFinancialFence::lock();
            AccountingPeriodGuard::lock();
            [$record, $row, $source, $snapshot] = $this->context($batch, $payment, $actor);
            $paid = $this->forPosting($record, $row, $payment, $actor);
            abort_unless($version === 1 && hash_equals($this->token($paid, $snapshot, $actor), $token), 409);
            if ($paid->journal_id !== null) {
                abort_unless($source->status_payment === 'POSTED' && (int) $paid->posted_by === (int) $actor['id'], 409);
                return $paid->journal_id;
            }
            abort_unless($source->status_payment === 'PAID' && (int) $paid->version === $version, 409);
            abort_if(JournalHeader::where('payment_id', $payment)->lockForUpdate()->first(), 409, 'Pengajuan sudah memiliki jurnal.');
            abort_if(DB::table('accounting_periods')->where('month', substr($paid->paid_date, 0, 7))
                ->lockForUpdate()->value('closed'), 409, 'Periode akuntansi terkunci.');
            $this->assertProof($paid);
            abort_unless($this->expense($snapshot['accounting']['expense']['account_code']) === $snapshot['accounting']['expense'], 409);
            $funding = PaymentFundingAccount::resolve($record->funding_account);
            abort_unless($funding === Workflow::BATCH_BANK && $snapshot['accounting']['funding'] === $funding, 409);

            $amount = (string) $paid->amount;
            $lines = [
                ['account_code' => $snapshot['accounting']['expense']['account_code'], 'position' => 'DEBET', 'amount' => $amount],
                ['account_code' => $funding, 'position' => 'KREDIT', 'amount' => $amount],
            ];
            try {
                LegacyFinancialFence::assertBankCapacity($lines);
            } catch (RuleViolation $error) {
                abort(409, $error->getMessage());
            }
            $journal = PostingService::post([
                'transaction_date' => $paid->paid_date, 'journal_type' => 'PAYMENT_PLAN',
                'transaction_type' => 'PAYMENT PLAN DIRECT EXPENSE', 'currency_code' => 'IDR',
                'source_doc_no' => $snapshot['doc'], 'notes' => 'Pembayaran batch PP-'.$batch.' / '.$paid->bank_reference,
                'payment_id' => $payment, 'debit' => $amount, 'credit' => $amount,
            ], $lines, null, null, [
                'source_type' => 'ERP_PAYMENT_PLAN', 'source_id' => (string) $payment,
                'idempotency_key' => 'erp-payment:'.$actor['company'].':'.$payment,
                'actor_id' => (string) $actor['id'],
            ]);
            DB::table('erp_payment_confirmations')->where('company_id', $actor['company'])->where('payment_id', $payment)->update([
                'journal_id' => $journal->getKey(), 'posted_by' => $actor['id'], 'version' => 2,
                'posted_at' => now(), 'updated_at' => now(),
            ]);
            $source->update(['status_payment' => 'POSTED', 'id_akun' => $snapshot['accounting']['expense']['account_code'],
                'jenis_transaksi' => $funding]);

            return $journal->getKey();
        }, 3);
    }

    public function proof(int $batch, int $payment, array $actor)
    {
        abort_unless(self::enabled(), 404);
        abort_unless($this->workflow->batchPayments($batch, $actor)->contains('payment_id', $payment), 404);
        $paid = DB::table('erp_payment_confirmations')->where('company_id', $actor['company'])->where('payment_id', $payment)->first();
        abort_unless($paid, 404);
        $this->assertProof($paid);

        $filename = 'bukti-pembayaran-'.$payment.'.'.pathinfo($paid->proof_path, PATHINFO_EXTENSION);

        return Storage::disk('local')->download($paid->proof_path, $filename, [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function context(int $batch, int $payment, array $actor): array
    {
        $record = DB::table('erp_payment_batches')->where('company_id', $actor['company'])->where('id', $batch)->lockForUpdate()->first();
        abort_unless($record, 404);
        $row = $this->workflow->visible($actor)->where('batch_id', $batch)->where('payment_id', $payment)->lockForUpdate()->first();
        abort_unless($row, 404);
        abort_unless($record->director_approved_at && $record->authorized_at && $row->settlement_snapshot, 409);
        $source = PaymentPlan::with('details', 'divisi')->lockForUpdate()->findOrFail($payment);
        $snapshot = json_decode($row->settlement_snapshot, true, 512, JSON_THROW_ON_ERROR);
        abort_unless(isset($snapshot['accounting']) && bccomp((string) $source->nominal, $snapshot['amount'], 2) === 0
            && hash_equals($row->request_fingerprint, $this->workflow->fingerprint($source)), 409, 'Dasar akuntansi batch belum disetujui.');

        return [$record, $row, $source, $snapshot];
    }

    private function confirmation(int $payment, array $actor): ?object
    {
        return DB::table('erp_payment_confirmations')->where('company_id', $actor['company'])
            ->where('payment_id', $payment)->lockForUpdate()->first();
    }

    private function forPosting(object $batch, object $row, int $payment, array $actor): object
    {
        $paid = $this->confirmation($payment, $actor);
        abort_unless($paid, 409, 'Pembayaran belum dikonfirmasi.');
        abort_unless($this->canPostActor($batch, $row, $paid, $actor), 403);

        return $paid;
    }

    private function requireAccountant(array $actor): void
    {
        $this->requireControls();
        abort_unless(in_array(Workflow::ACCOUNTANT, $actor['roles'], true), 403);
    }

    private function requireControls(): void
    {
        abort_unless(self::enabled(), 404);
        abort_unless(self::controlsEnabled(), 409, 'Kontrol posting ERP belum aktif atau posting v33 masih aktif.');
    }

    private function expense(string $code): array
    {
        try {
            return SettlementExpenseAccount::forApproval($code);
        } catch (RuleViolation) {
            throw ValidationException::withMessages(['expense_coa' => 'COA beban tidak valid atau sudah berubah.']);
        }
    }

    private function token(object $paid, array $snapshot, array $actor): string
    {
        return hash_hmac('sha256', json_encode([
            $paid->company_id, $paid->payment_id, $paid->confirmed_by, $paid->bank_reference,
            $paid->paid_date, (string) $paid->amount, $paid->proof_hash, $snapshot, $actor['id'],
        ], JSON_THROW_ON_ERROR), config('app.key'));
    }

    private function assertProof(object $paid): void
    {
        $disk = Storage::disk('local');
        abort_unless($disk->exists($paid->proof_path)
            && hash_equals($paid->proof_hash, (string) hash_file('sha256', $disk->path($paid->proof_path))), 409, 'Bukti pembayaran hilang atau berubah.');
    }
}
