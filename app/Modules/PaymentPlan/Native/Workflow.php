<?php

namespace App\Modules\PaymentPlan\Native;

use App\Models\MasterDivisi;
use App\Models\PaymentPlan;
use App\Modules\Platform\Support\OperationalCompany;
use App\Support\PaymentFundingAccount;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Workflow
{
    public const BATCH_BANK = '111103';
    public const PLANNING_BANKS = [self::BATCH_BANK => 'Mandiri IDR 3', '111202' => 'Mandiri USD 2'];

    public const MANAGER = 'PPL_DIVISION_MANAGER';
    public const FINANCE = 'PPL_FINANCE_STAFF';
    public const FINANCE_MANAGER = 'PPL_FINANCE_MANAGER';
    public const DIRECTOR = 'PPL_DIRECTOR';
    public const GM = 'PPL_GENERAL_MANAGER';
    public const ACCOUNTANT = 'PPL_ACCOUNTANT';
    public const STAGES = [
        'submitted' => 'Menunggu approval pengajuan',
        'ready' => 'Siap disiapkan Keuangan',
        'director' => 'Menunggu approval batch Direktur',
        'gm' => 'Menunggu otorisasi General Manager',
        'authorized' => 'Diotorisasi General Manager',
        'paid' => 'Pembayaran terkonfirmasi',
        'rejected' => 'Ditolak Direktur',
    ];

    private const CENTRAL = [self::FINANCE, self::FINANCE_MANAGER, self::DIRECTOR, self::GM, self::ACCOUNTANT];

    public static function enabled(): bool
    {
        return (bool) config('payment_plan_erp.enabled');
    }

    public function actor(Request $request): array
    {
        abort_unless(self::enabled(), 404);
        $company = app(OperationalCompany::class)->authorizeRequest($request);
        $user = $request->user();
        if ($user->role === 'ADMIN') {
            return [
                'id' => $user->id,
                'company' => $company->id,
                'divisions' => MasterDivisi::where('status_aktif', true)->pluck('id_divisi')
                    ->map(static fn ($id) => (int) $id)->all(),
                'roles' => [self::MANAGER, ...self::CENTRAL],
                'is_admin' => true,
            ];
        }

        $roles = $user->platformRoles()->wherePivot('company_id', $company->id)
            ->whereIn('roles.code', [self::MANAGER, ...self::CENTRAL])->pluck('roles.code')->all();
        abort_if($roles === [], 403, 'Role Payment Plan ERP diperlukan.');

        $divisionIds = [];
        if (in_array(self::MANAGER, $roles, true)) {
            $scopes = config('payment_plan_erp.manager_division_codes', []);
            $codes = $scopes[strtolower($user->email)] ?? null;
            $query = MasterDivisi::where('status_aktif', true);
            $divisionIds = ($codes === null ? $query->whereKey($user->id_divisi) : $query->whereIn('kode_divisi', $codes))
                ->pluck('id_divisi')->map(fn ($id) => (int) $id)->all();
        }

        return ['id' => $user->id, 'company' => $company->id, 'divisions' => $divisionIds, 'roles' => $roles];
    }

    public function canSubmit(array $actor): bool
    {
        return in_array(self::MANAGER, $actor['roles'], true) && $actor['divisions'] !== [];
    }

    public function authorizeSubmission(array $actor, ?int $division = null): void
    {
        abort_unless($this->canSubmit($actor) && ($division === null || in_array($division, $actor['divisions'], true)), 403);
    }

    public function register(PaymentPlan $payment, array $actor, bool $requestApproval = false): void
    {
        $this->authorizeSubmission($actor, (int) $payment->id_divisi);
        DB::table('erp_payment_workflows')->insert([
            'payment_id' => $payment->id_payment, 'company_id' => $actor['company'],
            'requester_id' => $actor['id'],
            ...self::requestApprovalState($requestApproval),
            'request_fingerprint' => $this->fingerprint($payment->load('details', 'divisi')),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public static function requestApprovalState(bool $requestApproval): array
    {
        return [
            'request_approval_required' => $requestApproval,
            'request_status' => $requestApproval ? 'submitted' : 'ready',
        ];
    }

    public function visible(array $actor): Builder
    {
        $query = DB::table('erp_payment_workflows')->where('erp_payment_workflows.company_id', $actor['company']);
        if (! array_intersect($actor['roles'], self::CENTRAL)) {
            $query->whereIn('payment_id', PaymentPlan::query()->whereIn('id_divisi', $actor['divisions'])->select('id_payment'));
        }

        return $query;
    }

    public function legacyVisible(\Illuminate\Database\Eloquent\Builder $query, array $actor): \Illuminate\Database\Eloquent\Builder
    {
        $query->whereNotIn('id_payment', DB::table('erp_payment_workflows')->select('payment_id'));
        if (! array_intersect($actor['roles'], self::CENTRAL)) {
            $query->whereIn('id_divisi', $actor['divisions']);
        }

        return $query;
    }

    public function stage(Builder $query, ?string $stage): Builder
    {
        $batches = DB::table('erp_payment_batches')->select('id');
        return match ($stage) {
            'submitted', 'rejected' => $query->where('request_status', $stage),
            'ready' => $query->where('request_status', 'ready')->whereNull('batch_id'),
            'director' => $query->whereIn('batch_id', $batches->whereNull('director_approved_at')),
            'gm' => $query->whereIn('batch_id', $batches->whereNotNull('director_approved_at')->whereNull('authorized_at')),
            'authorized' => $query->whereIn('batch_id', $batches->whereNotNull('authorized_at')),
            'paid', 'posted' => $query->whereIn('payment_id', PaymentPlan::where('status_payment', strtoupper($stage))->select('id_payment')),
            default => $query,
        };
    }

    public static function stageKey(PaymentPlan $payment, ?object $stage): string
    {
        return match (true) {
            $payment->status_payment === 'POSTED' => 'posted',
            $payment->status_payment === 'PAID' => 'paid',
            (bool) $stage?->authorized_at => 'authorized',
            (bool) $stage?->director_approved_at => 'gm',
            (bool) $stage?->batch_id => 'director',
            default => $stage?->request_status ?? 'submitted',
        };
    }

    public static function mayDecideRequest(object $stage, array $actor): bool
    {
        return in_array(self::DIRECTOR, $actor['roles'], true)
            && (int) $stage->requester_id !== (int) $actor['id']
            && $stage->request_status === 'submitted'
            && (bool) $stage->request_approval_required;
    }

    public function decideRequest(int $id, array $actor, bool $approve, ?string $note): void
    {
        $this->requireRole($actor, self::DIRECTOR);
        DB::transaction(function () use ($id, $actor, $approve, $note) {
            $row = $this->visible($actor)->where('payment_id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if((int) $row->requester_id === (int) $actor['id'], 403);
            abort_unless($row->request_status === 'submitted' && $row->request_approval_required, 409);
            $payment = PaymentPlan::with('details', 'divisi')->lockForUpdate()->findOrFail($id);
            abort_unless(hash_equals($row->request_fingerprint, $this->fingerprint($payment)), 409);
            DB::table('erp_payment_workflows')->where('payment_id', $id)->update([
                'request_status' => $approve ? 'ready' : 'rejected', 'request_director_id' => $actor['id'],
                'request_decided_at' => now(), 'decision_note' => $note, 'updated_at' => now(),
            ]);
        }, 3);
    }

    public function canMake(array $actor): bool
    {
        return (bool) array_intersect($actor['roles'], [self::FINANCE, self::FINANCE_MANAGER]);
    }

    public static function isAccountPlanner(object $stage, array $actor): bool
    {
        return (bool) array_intersect($actor['roles'], [self::FINANCE, self::FINANCE_MANAGER])
            && ((int) $stage->requester_id !== $actor['id'] || ($actor['is_admin'] ?? false))
            && (int) $stage->request_director_id !== $actor['id'];
    }

    public static function canPlanAccounts(PaymentPlan $source, object $stage): bool
    {
        return $stage->request_status === 'ready' && $stage->batch_id === null
            && $source->status_payment === 'PENGAJUAN' && empty($source->journal_id);
    }

    public static function accountPlanRevision(object $stage): string
    {
        return hash('sha256', json_encode([
            $stage->request_fingerprint, $stage->planned_funding_account, $stage->planned_expense_coa,
        ], JSON_THROW_ON_ERROR));
    }

    public function batch(array $ids, array $actor, string $funding, string $date, array $recipientBanks = [], array $expenses = [], array $directOperatingExpenses = []): int
    {
        abort_unless($this->canMake($actor), 403);
        return DB::transaction(function () use ($ids, $actor, $funding, $date, $recipientBanks, $expenses, $directOperatingExpenses) {
            $rows = $this->visible($actor)->whereIn('payment_id', $ids)->orderBy('payment_id')->lockForUpdate()->get();
            abort_unless($rows->count() === count($ids), 404);
            if ($rows->contains(fn ($row) => $row->batch_id !== null || $row->request_status !== 'ready')) {
                throw ValidationException::withMessages(['payments' => 'Pilih hanya pengajuan yang siap dan belum masuk batch.']);
            }
            abort_if($rows->contains(fn ($row) => in_array((int) $actor['id'],
                [(int) $row->requester_id, (int) $row->request_director_id], true)), 403);
            if ($funding !== self::BATCH_BANK) {
                throw ValidationException::withMessages(['funding_account' => __('payment_account_plan.batch_idr_only')]);
            }
            if ($rows->contains(fn ($row) => $row->planned_funding_account !== null && $row->planned_funding_account !== $funding)) {
                throw ValidationException::withMessages(['funding_account' => __('payment_account_plan.batch_bank_mismatch')]);
            }
            $funding = PaymentFundingAccount::resolve($funding);
            $payments = PaymentPlan::with('details', 'divisi')->whereIn('id_payment', $ids)->orderBy('id_payment')->lockForUpdate()->get()->keyBy('id_payment');
            $total = $payments->reduce(fn (string $sum, PaymentPlan $payment) => bcadd($sum, (string) $payment->nominal, 2), '0.00');
            $balances = app(BatchBankBalances::class)->snapshot($actor['company'], $date, $funding, $total);
            $batch = DB::table('erp_payment_batches')->insertGetId([
                'company_id' => $actor['company'], 'maker_id' => $actor['id'],
                'funding_account' => $funding, 'business_date' => $date,
                'bank_balance_snapshot' => json_encode($balances, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
            ]);

            foreach ($rows as $row) {
                $payment = $payments->get($row->payment_id);
                abort_unless($payment && $payment->status_payment === 'PENGAJUAN'
                    && bccomp((string) $payment->nominal, '0', 2) > 0
                    && hash_equals($row->request_fingerprint, $this->fingerprint($payment)), 409);
                $snapshot = $this->paymentData($payment) + ['recipientBank' => $recipientBanks[$row->payment_id] ?? null];
                $expense = $expenses[$row->payment_id] ?? $row->planned_expense_coa;
                if ($row->planned_expense_coa !== null && $row->planned_expense_coa !== $expense) {
                    throw ValidationException::withMessages(['expense_coa' => __('payment_account_plan.batch_expense_mismatch')]);
                }
                $snapshot['plannedExpense'] = $row->planned_expense_coa;
                if (Accounting::enabled()) {
                    if (! in_array($directOperatingExpenses[$row->payment_id] ?? null, [1, '1'], true)) {
                        throw ValidationException::withMessages([
                            'direct_operating_expense' => 'Konfirmasi beban operasional langsung untuk setiap pengajuan yang dipilih.',
                        ]);
                    }
                    $snapshot['accounting'] = app(Accounting::class)->approveBasis($payment, $funding, $expense)
                        + ['confirmed_direct_operating_expense' => true];
                }
                DB::table('erp_payment_workflows')->where('payment_id', $row->payment_id)->update([
                    'batch_id' => $batch,
                    'settlement_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
            }

            return $batch;
        }, 3);
    }

    public function canViewBatches(array $actor): bool
    {
        return (bool) array_intersect($actor['roles'], self::CENTRAL);
    }

    public function getBatch(int $id, array $actor): object
    {
        abort_unless($this->canViewBatches($actor), 403);
        return $this->batchQuery($id, $actor)->firstOrFail();
    }

    public function batchPayments(int $id, array $actor): Collection
    {
        return $this->visible($actor)->where('batch_id', $id)->orderBy('payment_id')->get();
    }

    public function approveBatch(int $id, array $actor, bool $authorize): void
    {
        $this->requireRole($actor, $authorize ? self::GM : self::DIRECTOR);
        DB::transaction(function () use ($id, $actor, $authorize) {
            $row = $this->batchQuery($id, $actor)->lockForUpdate()->firstOrFail();
            abort_if($row->authorized_at || ($authorize ? ! $row->director_approved_at : $row->director_approved_at), 409);
            abort_if((int) $actor['id'] === (int) $row->maker_id
                || ($authorize && (int) $actor['id'] === (int) $row->director_id), 403);
            $payments = $this->batchPayments($id, $actor);
            abort_if($payments->contains(fn ($payment) => (int) $payment->requester_id === (int) $actor['id']), 403);

            $this->batchQuery($id, $actor)->update(($authorize
                ? ['authorizer_id' => $actor['id'], 'authorized_at' => now()]
                : ['director_id' => $actor['id'], 'director_approved_at' => now()]) + ['updated_at' => now()]);
        }, 3);
    }

    public function paymentData(PaymentPlan $payment): array
    {
        return [
            'doc' => $payment->no_transaksi, 'department' => $payment->divisi?->nama_divisi,
            'requestDate' => substr($payment->tgl_pengajuan, 0, 10),
            'createdAt' => $payment->created_at?->toISOString(), 'subject' => [$payment->keterangan],
            'purpose' => [$payment->keterangan], 'amount' => (string) $payment->nominal, 'currency' => 'IDR',
            'po' => $payment->ref_po_number, 'invoice' => $payment->ref_bill_number,
            'payee' => $payment->penerima_pj, 'recipientAccount' => $payment->rekening_va,
            'lines' => $payment->details->sortBy('id_detail')->values()->map(fn ($line) => [
                'description' => [$line->nama_item ?: $line->keterangan], 'qty' => (string) $line->qty,
                'unitPrice' => $line->harga_satuan === null ? null : (string) $line->harga_satuan,
                'total' => (string) $line->nominal,
            ])->all(),
        ];
    }

    public function fingerprint(PaymentPlan $payment): string
    {
        $inputs = [
            $this->paymentData($payment),
            $payment->details->sortBy('id_detail')->pluck('bukti_file', 'id_detail')->all(),
        ];
        $attachments = app(RequestAttachments::class)->forPayment($payment->id_payment);
        if ($attachments->isNotEmpty()) {
            $inputs[] = $attachments->map(static fn ($file) => [$file->id, $file->name, $file->sha256])->all();
        }

        return hash('sha256', json_encode($inputs, JSON_THROW_ON_ERROR));
    }

    private function batchQuery(int $id, array $actor): Builder
    {
        return DB::table('erp_payment_batches')->where('company_id', $actor['company'])->where('id', $id);
    }

    private function requireRole(array $actor, string $role): void
    {
        abort_unless(in_array($role, $actor['roles'], true), 403);
    }
}
