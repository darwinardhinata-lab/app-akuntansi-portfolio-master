<?php

namespace App\Modules\PaymentPlan\Native;

use App\Filament\Pages\NativePaymentSettlement;
use App\Http\Controllers\Controller as BaseController;
use App\Models\PaymentPlan;
use App\Models\User;
use App\Modules\PaymentPlan\Services\SettlementExpenseAccount;
use App\Support\PaymentFundingAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;

final class Controller extends BaseController
{
    public function __construct(private readonly Workflow $workflow, private readonly Accounting $accounting) {}

    public function decideRequest(Request $request, int $payment)
    {
        $actor = $this->workflow->actor($request);
        $input = $request->validate([
            'decision' => 'required|in:approve,reject',
            'note' => 'nullable|required_if:decision,reject|string|max:500',
        ]);
        $this->workflow->decideRequest($payment, $actor, $input['decision'] === 'approve', $input['note'] ?? null);

        return redirect()->route('payment.index')->with('success', 'Keputusan pengajuan tersimpan.');
    }

    public function batchForm(Request $request)
    {
        $actor = $this->workflow->actor($request);
        abort_unless($this->workflow->canMake($actor), 403);
        $payments = app(BatchPreparation::class)->candidates($actor)->with('divisi')->orderBy('id_payment')->paginate(50);
        $accounts = PaymentFundingAccount::options()->where('account_code', Workflow::BATCH_BANK);
        $plans = $this->workflow->visible($actor)->whereIn('payment_id', $payments->pluck('id_payment'))
            ->get(['payment_id', 'planned_funding_account', 'planned_expense_coa'])->keyBy('payment_id');

        $accountingEnabled = Accounting::enabled();
        $expenses = $accountingEnabled ? SettlementExpenseAccount::eligible()->orderBy('account_code')->get() : collect();

        return view('payment_plan.erp_batch_create', compact('payments', 'accounts', 'accountingEnabled', 'expenses', 'plans'));
    }

    public function createBatch(Request $request)
    {
        $id = app(BatchPreparation::class)->create($request, $request->only([
            'payments', 'funding_account', 'business_date', 'recipient_bank', 'expense_coa', 'direct_operating_expense',
        ]));

        return redirect()->route('payment.erp.batch', $id)->with('success', 'Batch siap dicetak dan diperiksa Direktur.');
    }

    public function batch(Request $request, int $batch)
    {
        $actor = $this->workflow->actor($request);
        $record = $this->workflow->getBatch($batch, $actor);
        $payments = $this->workflow->batchPayments($batch, $actor)->mapWithKeys(fn ($row) => [
            $row->payment_id => json_decode($row->settlement_snapshot, true, 512, JSON_THROW_ON_ERROR),
        ]);
        $total = $payments->reduce(fn (string $sum, array $payment) => bcadd($sum, $payment['amount'], 2), '0.00');

        $balances = $record->bank_balance_snapshot !== null
            ? json_decode($record->bank_balance_snapshot, true, 512, JSON_THROW_ON_ERROR)
            : BatchBankBalances::ACCOUNTS;
        $print = $request->boolean('print');
        $view = $print ? 'payment_plan.erp_batch_print' : 'payment_plan.erp_batch';
        $names = User::whereIn('id', array_filter([$record->maker_id, $record->director_id, $record->authorizer_id]))
            ->pluck('name', 'id');

        $accountingEnabled = Accounting::enabled();
        $confirmations = $accountingEnabled
            ? DB::table('erp_payment_confirmations')->where('company_id', $actor['company'])
                ->whereIn('payment_id', $payments->keys())->get()->keyBy('payment_id')
            : collect();

        return response()->view($view, compact('record', 'payments', 'total', 'actor', 'print', 'names', 'balances', 'accountingEnabled', 'confirmations'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function decideBatch(Request $request, int $batch)
    {
        $actor = $this->workflow->actor($request);
        $input = $request->validate(['decision' => 'required|in:approve,authorize']);
        $this->workflow->approveBatch($batch, $actor, $input['decision'] === 'authorize');

        return redirect()->route('payment.erp.batch', $batch)->with('success', 'Keputusan batch tersimpan.');
    }

    public function confirmPayment(Request $request, int $batch, int $payment)
    {
        $actor = $this->workflow->actor($request);
        $input = $request->validate([
            'version' => 'required|integer|in:0',
            'bank_reference' => 'required|string|max:100|regex:/\A[A-Za-z0-9][A-Za-z0-9_.\/-]*\z/',
            'amount' => ['required', 'string', 'regex:/\A[0-9]{1,18}(?:\.[0-9]{1,2})?\z/'],
            'paid_date' => 'required|date_format:Y-m-d',
            'proof' => 'required|file|mimetypes:application/pdf,image/png,image/jpeg|max:5120',
        ]);
        $this->accounting->confirm($batch, $payment, $actor, $input, $input['proof']);

        return $this->accountingRedirect($request, $batch)->with('success', 'Pembayaran terkonfirmasi.');
    }

    public function previewPosting(Request $request, int $batch, int $payment)
    {
        $inputs = $this->accounting->preview($batch, $payment, $this->workflow->actor($request));

        return response()->view('payment_plan.erp_post_preview', $inputs + compact('batch', 'payment'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function postJournal(Request $request, int $batch, int $payment)
    {
        $actor = $this->workflow->actor($request);
        $input = $request->validate(['version' => 'required|integer|in:1', 'token' => 'required|string|size:64']);
        $journal = $this->accounting->post($batch, $payment, $actor, (int) $input['version'], $input['token']);

        return $this->accountingRedirect($request, $batch)->with('success', 'Jurnal tersimpan: '.$journal);
    }

    private function accountingRedirect(Request $request, int $batch): \Illuminate\Http\RedirectResponse
    {
        return $request->routeIs('payment.erp.panel.*')
            ? redirect()->to(NativePaymentSettlement::getUrl(['batch' => $batch], panel: 'erp'))
            : redirect()->route('payment.erp.batch', $batch);
    }

    public function paymentProof(Request $request, int $batch, int $payment)
    {
        return $this->accounting->proof($batch, $payment, $this->workflow->actor($request));
    }

    public function printForm(Request $request, int $payment, string $form)
    {
        $actor = $this->workflow->actor($request);
        $row = $this->workflow->visible($actor)->where('payment_id', $payment)->firstOrFail();
        $record = PaymentPlan::with('details', 'divisi')->findOrFail($payment);
        $data = $this->workflow->paymentData($record);

        if ($form === 'settlement') {
            abort_unless($row->batch_id && $row->settlement_snapshot, 404);
            $batch = $this->workflow->getBatch($row->batch_id, $actor);
            $data = json_decode($row->settlement_snapshot, true, 512, JSON_THROW_ON_ERROR);
            $data['settlement'] = [
                'number' => 'PP-'.$batch->id, 'gross' => $data['amount'], 'businessDate' => $batch->business_date,
                'preparedName' => User::whereKey($batch->maker_id)->value('name'), 'preparedAt' => $batch->created_at,
            ];
            if ($batch->authorized_at) {
                $data['bankRelease'] = [
                    'actor' => User::whereKey($batch->authorizer_id)->value('name'), 'at' => $batch->authorized_at,
                ];
            }
        }
        $data['createdName'] = User::whereKey($row->requester_id)->value('name');
        if ($row->request_status === 'ready' && $row->request_director_id) {
            $data['requestApproval'] = [
                'actor' => User::whereKey($row->request_director_id)->value('name'), 'at' => $row->request_decided_at,
            ];
        }
        $attachments = $record->details->filter(fn ($line) => $this->privatePath($line->bukti_file))
            ->values()->map(function ($line) use ($payment) {
                $url = route('payment.erp.attachment', ['payment' => $payment, 'detail' => $line->id_detail], false);
                return [
                    'name' => preg_replace('/^[0-9a-f-]{36}_\d+_\d+_/', '', basename($line->bukti_file)),
                    'sha256' => null,
                    'kind' => 'request', 'date' => $line->created_at?->toDateString(), 'url' => $url,
                    'image' => preg_match('/\.(png|jpe?g)$/iD', $line->bukti_file) ? $url : null,
                ];
            });

        $attachments = app(RequestAttachments::class)->forPayment($payment)->map(static function ($file) use ($payment) {
            $url = route('payment.erp.request-attachments.preview', [$payment, $file->id], false);
            return [
                'name' => $file->name, 'sha256' => $file->sha256, 'kind' => 'request',
                'date' => substr($file->created_at, 0, 10), 'url' => $url,
                'image' => str_starts_with($file->mime, 'image/') ? $url : null,
            ];
        })->concat($attachments)->values();

        $translations = app(\App\Services\PaymentPrintTranslations::class)
            ->forPrint($data, (int) $actor['company'], $request->string('source_language', 'id')->value());

        return response()->view('payment_plan.reference_print', [
            'payment' => $data, 'attachments' => $attachments, 'form' => $form, 'portraitSettlement' => true,
            'translations' => $translations,
        ])->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }

    public function requestAttachments(Request $request, int $payment)
    {
        return response()->view('payment_plan.erp_request_attachments', $this->requestAttachmentData($request, $payment))
            ->header('Cache-Control', 'private, no-store');
    }

    public function requestAttachmentData(Request $request, int $payment): array
    {
        $actor = $this->workflow->actor($request);
        $row = $this->workflow->visible($actor)->where('payment_id', $payment)->firstOrFail();
        $record = PaymentPlan::findOrFail($payment);
        $manager = app(RequestAttachments::class);

        return [
            'payment' => $record, 'files' => $manager->forPayment($payment),
            'editable' => $manager->canEdit($row, $actor, $request->user()->role === 'ADMIN'),
        ];
    }

    public function requestAttachmentPreview(Request $request, int $payment, int $attachment)
    {
        $actor = $this->workflow->actor($request);
        abort_unless($this->workflow->visible($actor)->where('payment_id', $payment)->exists(), 404);
        $service = app(RequestAttachments::class);
        $file = $service->forPayment($payment)->firstWhere('id', $attachment);
        abort_unless($file, 404);

        return $service->preview($file);
    }

    public function requestAttachmentSave(Request $request, int $payment, ?int $attachment = null)
    {
        $request->validate(['attachment' => RequestAttachments::FILE_RULE]);
        app(RequestAttachments::class)->change($request, $payment, $attachment, $request->file('attachment'));

        return $this->attachmentsRedirect($request, $payment)->with('success', __('payment_plan_form.attachment_saved'));
    }

    public function requestAttachmentDelete(Request $request, int $payment, int $attachment)
    {
        app(RequestAttachments::class)->change($request, $payment, $attachment, null);

        return $this->attachmentsRedirect($request, $payment)->with('success', __('payment_plan_form.attachment_removed'));
    }

    private function attachmentsRedirect(Request $request, int $payment): \Illuminate\Http\RedirectResponse
    {
        if ($request->routeIs('payment.erp.panel.documents.*')) {
            return redirect(\App\Filament\Pages\NativePaymentTools::getUrl(['tool' => 'documents', 'payment' => $payment], panel: 'erp'));
        }

        return redirect()->route('payment.erp.request-attachments.index', $payment);
    }

    public function attachment(Request $request, int $payment, int $detail)
    {
        $actor = $this->workflow->actor($request);
        abort_unless($this->workflow->visible($actor)->where('payment_id', $payment)->exists(), 404);
        $path = PaymentPlan::findOrFail($payment)->details()->whereKey($detail)->value('bukti_file');
        abort_unless($this->privatePath($path) && Storage::disk('local')->exists($path), 404);
        $mime = Storage::disk('local')->mimeType($path);
        abort_unless(in_array($mime, ['image/png', 'image/jpeg', 'application/pdf'], true), 404);

        return Storage::disk('local')->response($path, null, [
            'Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ], $mime === 'application/pdf' ? 'attachment' : 'inline');
    }

    private function privatePath(?string $path): bool
    {
        return is_string($path) && preg_match('~\Aerp-payment/[a-zA-Z0-9_.-]+\z~D', $path) === 1;
    }
}
