<?php

namespace App\Modules\PaymentPlan\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PaymentPlan\Domain\RuleViolation;
use App\Modules\PaymentPlan\Services\Idr3MovementHistory;
use App\Modules\PaymentPlan\Services\SettlementExpenseAccount;
use App\Modules\PaymentPlan\Services\WorkflowStore;
use App\Modules\PaymentPlan\Support\ErpActor;
use Illuminate\Http\Request;

final class WorkflowController extends Controller
{
    public static function isPrimary(): bool
    {
        return ! \App\Modules\PaymentPlan\Native\Workflow::enabled() && config('payment_plan_v33.primary_navigation') && config('payment_plan_v33.enabled')
            && config('payment_plan_v33.bank_workflow');
    }

    public function workspace(Request $request)
    {
        $actor = app(ErpActor::class)->resolve($request);
        abort_unless(config('payment_plan_v33.bank_workflow'), 404);
        if (self::isPrimary()) {
            if (!$request->routeIs('payment.index')) {
                return redirect()->route('payment.index');
            }

            return response()->view('payment_plan.workspace', ['actor' => $actor, 'endpoints' => self::workspaceEndpoints()])
                ->header('Cache-Control', 'private, no-store');
        }

        abort_unless(\App\Filament\Pages\BankPayments::canAccess(), 403);
        return redirect()->to(\App\Filament\Pages\BankPayments::getUrl(panel: 'erp'));
    }

    public static function workspaceEndpoints(): array
    {
        return [
            'data' => route('payment-plan-v33.data'), 'request' => route('payment-plan-v33.request'),
            'action' => route('payment-plan-v33.action'), 'attachment' => route('payment-plan-v33.attachment'),
            'accountingPayment' => route('payment-plan-v33.accounting-payment'),
            'download' => url('/payment-plan/api/attachment'), 'purchaseBills' => route('payment-plan-v33.purchase-bills'),
            'print' => url('/payment-plan/bank'),
        ];
    }

    public function data(Request $request)
    {
        $actor = app(ErpActor::class)->resolve($request);
        $domain = new \App\Modules\PaymentPlan\Domain\V33ApprovalDomain(fn () => new \DateTimeImmutable());
        $rows = \Illuminate\Support\Facades\DB::table('ppl_requests')->where('company_id', $actor['company_id'])->orderByDesc('created_at')->get();
        $requests = [];
        foreach ($rows as $row) {
            $payload = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
            if (!$domain->canSee($actor, $payload)) continue;
            $supported = in_array($payload['category'], ['services', 'raw_ap'], true)
                && ($payload['category'] !== 'raw_ap' || config('payment_plan_v33.ap_allocations'));
            $actions = $supported && config('payment_plan_v33.bank_workflow') ? $domain->bankQueueActions($payload, $actor) : [];
            $actions = array_values(array_filter($actions, fn ($action) =>
                (!in_array($action, \App\Modules\PaymentPlan\Services\BankPaymentControl::ACTIONS, true) || config('payment_plan_v33.reservations'))
                && ($action !== 'post_external' || config('payment_plan_v33.posting'))));
            $accountingReady = config('payment_plan_v33.accounting_queue') && in_array('post_external', $actions, true);
            if (config('payment_plan_v33.accounting_queue')) $actions = array_values(array_diff($actions, ['post_external']));
            $requests[] = ['request' => $payload, 'version' => $row->version, 'actions' => $actions, 'accountingReady' => $accountingReady];
        }
        $purchaseBills = [];
        $bankBalances = [];
        $finance = (bool) array_intersect($actor['roles'], Idr3MovementHistory::ROLES);
        if ($finance && config('payment_plan_v33.bank_workflow')) {
            \Illuminate\Support\Facades\DB::transaction(function () use ($actor, &$purchaseBills, &$bankBalances) {
                $settings = (new \App\Modules\PaymentPlan\Services\BankPaymentControl())->lockContext($actor['company_id']);
                $bankBalances = $settings['_erp_projection'] ?? [];
                if (!config('payment_plan_v33.ap_allocations')) return;
                foreach (\App\Models\PurchaseBill::whereIn('payment_status', ['UNPAID', 'PARTIAL'])->orderBy('id')->limit(200)->get() as $bill) {
                    try {
                        $purchaseBills[] = (new \App\Modules\PaymentPlan\Services\PurchaseBillAllocation())->source($bill->id, $actor['company_id']);
                    } catch (RuleViolation $exception) {
                        $purchaseBills[] = ['id' => $bill->id, 'number' => $bill->bill_number, 'blocked' => $exception->rule];
                    }
                }
            });
        }
        $expenseAccounts = [];
        if (config('payment_plan_v33.expense_coa_per_settlement') && config('payment_plan_v33.bank_workflow')
            && array_intersect($actor['roles'], ['finance_staff', 'finance_manager'])) {
            $expenseAccounts = SettlementExpenseAccount::eligible()->orderBy('account_code')
                ->get(['account_code', 'account_name']);
        }
        return response()->json(compact('actor', 'requests', 'purchaseBills', 'bankBalances', 'expenseAccounts'));
    }

    public function idr3Movements(Request $request, Idr3MovementHistory $history)
    {
        abort_unless(config('payment_plan_v33.bank_workflow') && config('payment_plan_v33.erp_bank_balance')
            && isset(config('payment_plan_v33.payment_accounts')['idr3']), 404);
        abort_unless(\App\Filament\Pages\BankPayments::canAccess(), 403);
        $actor = app(ErpActor::class)->resolve($request);
        abort_unless(array_intersect($actor['roles'], Idr3MovementHistory::ROLES), 403);
        $validation = validator($request->query(), [
            'start' => 'sometimes|required|date_format:Y-m-d', 'end' => 'sometimes|required|date_format:Y-m-d',
            'page' => 'sometimes|required|integer|min:1|max:100000',
        ]);
        abort_if($validation->fails(), 422, __('idr3.period_error'));
        return response()->view('payment_plan.idr3_movements', $history->read($actor, $validation->validated()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function purchaseBills(Request $request)
    {
        $actor = app(ErpActor::class)->resolve($request);
        abort_unless(config('payment_plan_v33.bank_workflow') && config('payment_plan_v33.ap_allocations'), 404);
        abort_unless(array_intersect($actor['roles'], ['finance_staff', 'finance_manager', 'accountant', 'director', 'maker', 'general_manager']), 403);
        $input = $request->validate(['q' => 'nullable|string|max:100', 'page' => 'sometimes|integer|min:1']);
        return \Illuminate\Support\Facades\DB::transaction(function () use ($actor, $input) {
            (new \App\Modules\PaymentPlan\Services\BankPaymentControl())->lockContext($actor['company_id']);
            $query = \App\Models\PurchaseBill::whereIn('payment_status', ['UNPAID', 'PARTIAL']);
            if (($input['q'] ?? '') !== '') {
                $term = $input['q'];
                $query->where(fn ($q) => $q->where('bill_number', 'like', '%'.$term.'%')->orWhere('vendor_name', 'like', '%'.$term.'%'));
            }
            $page = $query->orderBy('id')->paginate(20, ['*'], 'page', $input['page'] ?? 1);
            $items = [];
            foreach ($page as $bill) {
                try {
                    $item = (new \App\Modules\PaymentPlan\Services\PurchaseBillAllocation())->source($bill->id, $actor['company_id']);
                } catch (RuleViolation $exception) {
                    $item = ['id' => $bill->id, 'number' => $bill->bill_number, 'blocked' => $exception->rule];
                }
                $items[] = $item + ['vendor' => $bill->vendor_name, 'date' => (string) $bill->bill_date, 'status' => $bill->payment_status];
            }
            return response()->json(['items' => $items, 'page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total()]);
        });
    }

    public function printRequest(Request $request, string $id)
    {
        $actor = app(ErpActor::class)->resolve($request);
        abort_unless(config('payment_plan_v33.bank_workflow'), 404);
        $row = \Illuminate\Support\Facades\DB::table('ppl_requests')->where('company_id', $actor['company_id'])->where('id', $id)->first();
        abort_unless($row, 404);
        $payload = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
        abort_unless((new \App\Modules\PaymentPlan\Domain\V33ApprovalDomain(fn () => new \DateTimeImmutable()))->canSee($actor, $payload), 403);
        $form = $request->query('form');
        if ($form !== null) {
            abort_unless(in_array($form, ['request', 'settlement'], true), 404);
            abort_if($form === 'settlement' && empty($payload['settlement']), 404);

            return $this->printReferenceForm($form, $row, $payload, $actor['company_id']);
        }

        $events = \Illuminate\Support\Facades\DB::table('ppl_events')->where('company_id', $actor['company_id'])
            ->where('request_id', $id)->orderBy('version')->get(['event', 'actor_user_id', 'version', 'created_at']);
        $photos = \Illuminate\Support\Facades\DB::table('ppl_attachments')->where('company_id', $actor['company_id'])
            ->where('request_id', $id)->whereNull('archived_at')->whereIn('mime', ['image/png', 'image/jpeg', 'image/webp'])->get();
        return response()->view('payment_plan.bank_print', compact('payload', 'row', 'events', 'photos'))
            ->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }

    private function printReferenceForm(string $form, object $row, array $payload, int $companyId)
    {
        $department = (string) ($payload['department'] ?? '');
        if (ctype_digit($department)) {
            $department = \App\Models\MasterDivisi::find($department)?->nama_divisi ?? '';
        }

        $attachments = \Illuminate\Support\Facades\DB::table('ppl_attachments')
            ->where('company_id', $companyId)->where('request_id', $row->id)->whereNull('archived_at')
            ->when($form === 'request', fn ($query) => $query->where('kind', 'request'))
            ->orderBy('created_at')->orderBy('id')->get()
            ->map(fn ($file) => [
                'name' => $file->name,
                'kind' => $file->kind,
                'sha256' => substr($file->sha256, 0, 16),
                'date' => substr($file->created_at, 0, 10),
                'url' => route('payment-plan-v33.download', $file->id, false),
                'image' => in_array($file->mime, ['image/png', 'image/jpeg', 'image/webp'], true)
                    ? route('payment-plan-v33.download', ['id' => $file->id, 'preview' => 1], false) : null,
            ]);
        $payment = \Illuminate\Support\Arr::only($payload, [
            'doc', 'createdName', 'createdAt', 'requestDate', 'subject', 'purpose', 'amount', 'currency',
            'po', 'invoice', 'payee', 'recipientBank', 'recipientAccount', 'stage', 'category',
            'lines', 'settlement', 'managerAcknowledgement', 'requestApproval', 'bankRelease',
        ]);
        $payment['department'] = $department;

        $translations = app(\App\Services\PaymentPrintTranslations::class)
            ->forPrint($payment, $companyId, request()->string('source_language', 'id')->value());

        return response()->view('payment_plan.reference_print', compact('form', 'payment', 'attachments', 'translations'))
            ->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }

    public function create(Request $request)
    {
        abort_if(\App\Modules\PaymentPlan\Native\Workflow::enabled(), 404);
        $actor = app(ErpActor::class)->resolve($request);
        try {
            return response()->json(app(\App\Modules\PaymentPlan\Services\BankRequestStore::class)->create($request->all(), $actor), 201);
        } catch (RuleViolation $exception) {
            return response()->json(['error' => $exception->rule], $exception->httpStatus);
        }
    }

    public function attachment(Request $request)
    {
        abort_if(\App\Modules\PaymentPlan\Native\Workflow::enabled(), 404);
        $actor = app(ErpActor::class)->resolve($request);
        $data = $request->validate(['id' => 'required|uuid', 'version' => 'required|integer|min:1', 'kind' => 'required|in:request,settlement,payment', 'file' => 'required|file|max:10240']);
        try {
            return response()->json(app(\App\Modules\PaymentPlan\Services\PrivateAttachmentStore::class)->add($data['id'], (int) $data['version'], $data['kind'], $request->file('file'), $actor));
        } catch (RuleViolation $exception) {
            return response()->json(['error' => $exception->rule], $exception->httpStatus);
        }
    }

    public function download(Request $request, string $id)
    {
        $evidence = \Illuminate\Support\Facades\DB::table('ppl_attachments')->where('id', $id)->whereNotNull('reconciliation_id')->first();
        if ($evidence) {
            $service = app(\App\Modules\PaymentPlan\Services\PrivateAttachmentStore::class);
            $archivedReview = (bool) $evidence->archived_at;
            $company = $archivedReview ? $service->archivedReconciliationCompany() : $service->reconciliationCompany();
            abort_unless((int) $evidence->company_id === $company, 404);
            abort_unless(\Illuminate\Support\Facades\DB::table('ppl_ap_reconciliations')->where('id', $evidence->reconciliation_id)->where('company_id', $evidence->company_id)->exists(), 404);
            return $service->response($evidence, $request->boolean('preview'), $archivedReview);
        }
        $actor = app(ErpActor::class)->resolve($request);
        $db = \Illuminate\Support\Facades\DB::class;
        $attachment = $db::table('ppl_attachments')->where('company_id', $actor['company_id'])->where('id', $id)->first();
        abort_unless($attachment && !$attachment->archived_at, 404);
        $row = $db::table('ppl_requests')->where('company_id', $actor['company_id'])->where('id', $attachment->request_id)->first();
        abort_unless($row, 404);
        $payload = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
        abort_unless((new \App\Modules\PaymentPlan\Domain\V33ApprovalDomain(fn () => new \DateTimeImmutable()))->canSee($actor, $payload), 403);
        return app(\App\Modules\PaymentPlan\Services\PrivateAttachmentStore::class)->response($attachment, $request->boolean('preview'));
    }

    public function accountingPayment(Request $request)
    {
        abort_if(\App\Modules\PaymentPlan\Native\Workflow::enabled(), 404);
        $actor = app(ErpActor::class)->resolve($request);
        $data = $request->validate([
            'action' => 'required|in:preview,post', 'id' => 'required|uuid', 'version' => 'required|integer|min:1',
            'token' => ['required_if:action,post', 'prohibited_if:action,preview', 'regex:/\A[a-f0-9]{64}\z/D'],
        ]);
        try {
            $accounting = new \App\Modules\PaymentPlan\Services\AccountingPayment($actor);
            $result = $data['action'] === 'preview'
                ? $accounting->preview($data['id'], (int) $data['version'])
                : $accounting->post($data['id'], (int) $data['version'], $data['token']);
            return response()->json($result)->header('Cache-Control', 'private, no-store');
        } catch (RuleViolation $exception) {
            return response()->json(['error' => $exception->rule], $exception->httpStatus);
        }
    }

    public function action(Request $request)
    {
        abort_if(\App\Modules\PaymentPlan\Native\Workflow::enabled(), 404);
        $actor = app(ErpActor::class)->resolve($request);
        $data = $request->validate([
            'id' => 'required|uuid', 'version' => 'required|integer|min:1',
            'mutationId' => 'required|string|max:100', 'action' => 'required|string|max:50', 'input' => 'present|array',
            'input.checked' => 'sometimes|boolean', 'input.reason' => 'sometimes|nullable|string|max:2000',
            'input.reference' => 'sometimes|nullable|string|max:500',
            'input.base' => 'sometimes|decimal:0,2|min:0.01', 'input.vat' => 'sometimes|decimal:0,2|min:0',
            'input.withholding' => 'sometimes|decimal:0,2|min:0', 'input.fees' => 'sometimes|decimal:0,2|min:0',
            'input.coa' => 'sometimes|string|max:20', 'input.sourceId' => 'sometimes|string|max:20',
            'input.revisedCeiling' => 'sometimes|boolean', 'input.paidDate' => 'sometimes|date_format:Y-m-d',
            'input.result' => 'sometimes|in:pending,failed',
        ]);
        try {
            if ($data['action'] === 'post_external' && config('payment_plan_v33.accounting_queue')) {
                throw new RuleViolation('ac_use_payment_flow', 409);
            }
            $store = new WorkflowStore(fn () => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
            return response()->json($store->action($data['id'], (int) $data['version'], $data['mutationId'], $data['action'], $data['input'] ?? [], $actor));
        } catch (RuleViolation $exception) {
            return response()->json(['error' => $exception->rule], $exception->httpStatus);
        }
    }
}