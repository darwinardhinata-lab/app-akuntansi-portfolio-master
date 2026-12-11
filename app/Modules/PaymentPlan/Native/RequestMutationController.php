<?php

namespace App\Modules\PaymentPlan\Native;

use App\Models\PaymentCategory;
use App\Models\PaymentPlan;
use App\Models\SystemLog;
use App\Support\PaymentPlanProtection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class RequestMutationController
{
    public function __construct(private readonly Workflow $workflow, private readonly RequestAttachments $attachments) {}

    public static function isDraft(PaymentPlan $record, object $stage): bool
    {
        return $record->status_payment === 'PENGAJUAN'
            && empty($record->journal_id)
            && $stage->batch_id === null && $stage->request_decided_at === null
            && in_array($stage->request_status, ['submitted', 'ready'], true);
    }

    public static function revision(PaymentPlan $record, object $stage): string
    {
        return hash('sha256', json_encode([
            $stage->request_fingerprint, $stage->request_status, (bool) $stage->request_approval_required,
            $record->getAttributes(),
            $record->details->sortBy('id_detail')->values()->map->getAttributes()->all(),
        ], JSON_THROW_ON_ERROR));
    }

    public function edit(Request $request, int $payment)
    {
        $actor = $this->workflow->actor($request);
        [$stage, $record] = $this->load($actor, $request, $payment, false);
        $categories = PaymentCategory::active()->orderBy('name')->pluck('name');
        if (!$categories->contains($record->kategori_payment)) {
            $categories->prepend($record->kategori_payment);
        }

        return response()->view('payment_plan.erp_request_edit', [
            'payment' => $record, 'categories' => $categories, 'revision' => self::revision($record, $stage),
            'requestApproval' => (bool) $stage->request_approval_required,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, int $payment)
    {
        $actor = $this->workflow->actor($request);
        $data = $request->validate([
            'revision' => 'required|string|size:64',
            'request_initial_approval' => 'sometimes|boolean',
            'tgl_pengajuan' => 'required|date_format:Y-m-d',
            'tgl_transaksi' => 'nullable|date_format:Y-m-d',
            'jatuh_tempo' => 'nullable|date_format:Y-m-d',
            'kategori_payment' => 'required|string|max:255',
            'vendor_toko' => 'required|string|max:100',
            'penerima_pj' => 'required|string|max:100',
            'rekening_va' => 'nullable|string|max:150',
            'nama_toko_link' => 'nullable|string|max:150',
            'keterangan' => 'nullable|string|max:5000',
            'items' => 'required|array|min:1|max:250',
            'items.*.id' => 'nullable|integer|distinct|min:1',
            'items.*.remove' => 'nullable|boolean',
            'items.*.nama_item' => 'nullable|string|max:255',
            'items.*.keterangan' => 'required|string|max:5000',
            'items.*.satuan' => 'nullable|string|max:20',
            'items.*.qty' => ['required', 'regex:/^\d{1,8}(?:\.\d{1,2})?$/D', 'numeric', 'min:0.01'],
            'items.*.harga_satuan' => ['nullable', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/D'],
            'items.*.nominal' => ['nullable', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/D'],
        ]);

        DB::transaction(function () use ($request, $payment, $actor, $data) {
            [$stage, $record] = $this->load($actor, $request, $payment, true);
            $this->assertRevision($record, $stage, $data['revision']);
            $this->validateCategory($data['kategori_payment'], $record);
            $approval = Workflow::requestApprovalState((bool) ($data['request_initial_approval'] ?? $stage->request_approval_required));
            $this->saveItems($record, $data['items']);

            $record->fill(collect($data)->only([
                'tgl_pengajuan', 'jatuh_tempo', 'kategori_payment', 'nama_toko_link', 'keterangan',
            ])->all());
            $record->forceFill([
                'tgl_transaksi' => $data['tgl_transaksi'] ?? $data['tgl_pengajuan'],
                'vendor_toko' => mb_strtoupper($data['vendor_toko']),
                'penerima_pj' => mb_strtoupper($data['penerima_pj']),
                'rekening_va' => mb_strtoupper($data['rekening_va'] ?? ''),
                'last_editor_user_id' => $actor['id'],
            ])->save();
            $record->refresh()->load('details', 'divisi');

            DB::table('erp_payment_workflows')->where('payment_id', $payment)->update($approval + [
                'request_fingerprint' => $this->workflow->fingerprint($record),
                'planned_funding_account' => null, 'planned_expense_coa' => null, 'updated_at' => now(),
            ]);
            SystemLog::record('UPDATE', 'Payment Plan', 'Mengubah pengajuan '.$record->no_transaksi);
        }, 3);

        return redirect()->route('payment.index')->with('success', __('payment_request_edit.saved'));
    }

    public function destroy(Request $request, int $payment)
    {
        $actor = $this->workflow->actor($request);
        $data = $request->validate(['revision' => 'required|string|size:64']);

        DB::transaction(function () use ($request, $payment, $actor, $data) {
            [$stage, $record] = $this->load($actor, $request, $payment, true);
            $this->assertRevision($record, $stage, $data['revision']);
            $paths = $this->attachments->forPayment($payment)->pluck('path')->merge($record->details->pluck('bukti_file'));
            DB::table('erp_payment_request_attachments')->where('payment_id', $payment)->delete();
            DB::table('erp_payment_workflows')->where('payment_id', $payment)->delete();
            $record->delete();
            $this->retireFiles($paths);
            SystemLog::record('DELETE', 'Payment Plan', 'Menghapus pengajuan '.$record->no_transaksi);
        }, 3);

        return redirect()->route('payment.index')->with('success', __('erp.payment_unpaid_deleted'));
    }

    private function load(array $actor, Request $request, int $payment, bool $lock): array
    {
        $stage = $this->workflow->visible($actor)->where('payment_id', $payment)
            ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        abort_unless($request->user()->role === 'ADMIN' || (int) $stage->requester_id === (int) $actor['id'], 403);
        $record = PaymentPlan::with('details', 'divisi')->when($lock, fn ($query) => $query->lockForUpdate())
            ->findOrFail($payment);
        abort_unless(self::isDraft($record, $stage) && !PaymentPlanProtection::hasJournal($record), 409, __('payment_request_edit.locked'));

        return [$stage, $record];
    }

    private function assertRevision(PaymentPlan $record, object $stage, string $revision): void
    {
        abort_unless(hash_equals(self::revision($record, $stage), $revision)
            && hash_equals($stage->request_fingerprint, $this->workflow->fingerprint($record)), 409, __('payment_request_edit.stale'));
    }

    private function validateCategory(string $category, PaymentPlan $record): void
    {
        if ($category !== $record->kategori_payment && !PaymentCategory::active()->where('name', $category)->exists()) {
            throw ValidationException::withMessages(['kategori_payment' => __('payment_request_edit.invalid_category')]);
        }
    }

    private function saveItems(PaymentPlan $record, array $updates): void
    {
        $existing = $record->details->keyBy('id_detail');
        $submittedIds = collect($updates)->pluck('id')->filter()->map(fn ($id) => (int) $id)->sort()->values()->all();
        if ($submittedIds !== $existing->keys()->map(fn ($id) => (int) $id)->sort()->values()->all()) {
            throw ValidationException::withMessages(['items' => __('payment_request_edit.stale')]);
        }

        $total = $qty = '0.00';
        $retired = collect();
        foreach ($updates as $item) {
            $line = $existing->get($item['id'] ?? 0);
            if (!empty($item['remove'])) {
                if ($line) {
                    $retired->push($line->bukti_file);
                    $line->delete();
                }
                continue;
            }

            $price = $item['harga_satuan'] ?? null;
            $amount = $price !== null
                ? bcdiv(bcadd(bcmul($price, $item['qty'], 4), '0.005', 4), '1', 2)
                : bcadd($item['nominal'] ?? '0', '0', 2);
            $total = bcadd($total, $amount, 2);
            $qty = bcadd($qty, $item['qty'], 2);
            if (bccomp($total, '10000000000000', 2) >= 0 || bccomp($qty, '100000000', 2) >= 0) {
                throw ValidationException::withMessages(['items' => __('payment_request_edit.invalid_total')]);
            }
            $fields = collect($item)->only(['nama_item', 'keterangan', 'qty'])->all()
                + ['satuan' => $item['satuan'] ?? 'Pcs', 'harga_satuan' => $price, 'nominal' => $amount];
            $line ? $line->update($fields) : $record->details()->create($fields);
        }
        if (bccomp($total, '0', 2) <= 0) {
            throw ValidationException::withMessages(['items' => __('payment_request_edit.invalid_total')]);
        }
        $record->forceFill(['nominal' => $total, 'qty' => $qty])->save();
        $this->retireFiles($retired);
    }

    private function retireFiles(\Illuminate\Support\Collection $paths): void
    {
        $private = $paths->filter(fn ($path) => is_string($path)
            && preg_match('~\A(?:erp-payment|erp-request-attachments)/[a-zA-Z0-9_.-]+\z~D', $path)
            && !in_array(basename($path), ['.', '..'], true))->unique()->values()->all();
        if ($private !== []) {
            DB::afterCommit(static function () use ($private): void {
                try {
                    Storage::disk('local')->delete($private);
                } catch (\Throwable $error) {
                    report($error);
                }
            });
        }
    }
}
