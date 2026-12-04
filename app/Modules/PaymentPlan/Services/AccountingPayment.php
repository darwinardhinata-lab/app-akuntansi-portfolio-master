<?php

namespace App\Modules\PaymentPlan\Services;

use App\Modules\PaymentPlan\Domain\RuleViolation;
use App\Modules\PaymentPlan\Domain\V33ApprovalDomain;
use App\Support\AccountingPeriodGuard;
use Illuminate\Support\Facades\DB;

final class AccountingPayment
{
    public function __construct(private readonly array $actor)
    {
        if (!config('payment_plan_v33.accounting_queue')) throw new RuleViolation('disabled', 404);
        if (!in_array('accountant', $actor['roles'], true)) throw new RuleViolation('role_denied', 403);
        if (!config('payment_plan_v33.posting') || !config('payment_plan_v33.bank_workflow')
            || !config('payment_plan_v33.reservations') || !config('platform.posting_intents_enabled')) {
            throw new RuleViolation('posting_disabled', 409);
        }
    }

    public function preview(string $id, int $version): array
    {
        return DB::transaction(function () use ($id, $version) {
            (new BankPaymentControl())->lockContext($this->actor['company_id'], false);
            $row = DB::table('ppl_requests')->where('company_id', $this->actor['company_id'])->where('id', $id)->lockForUpdate()->first();
            if (!$row) throw new RuleViolation('not_found', 404);
            if ((int) $row->version !== $version) throw new RuleViolation('stale_version', 409);
            return $this->basis(json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR), $version);
        }, 3);
    }

    public function post(string $id, int $version, string $token): array
    {
        $store = new WorkflowStore(fn () => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        // Stable across network retries, independent of client-generated mutation IDs.
        return $store->action($id, $version, 'ac-preview:'.$token, 'post_external', [
            'checked' => true, 'reference' => 'AC:'.$id,
        ], $this->actor, function (array $payload, int $expected) use ($token) {
            if (AccountingPeriodGuard::enabled()) AccountingPeriodGuard::lock();
            if (!hash_equals($this->basis($payload, $expected, true)['token'], $token)) {
                throw new RuleViolation('ac_source_changed', 409);
            }
        });
    }

    private function basis(array $payload, int $version, bool $posting = false): array
    {
        $domain = new V33ApprovalDomain(fn () => new \DateTimeImmutable());
        if (!$domain->canSee($this->actor, $payload)) throw new RuleViolation('forbidden', 403);
        if ($payload['status'] !== 'paid') throw new RuleViolation('wrong_stage', 409);
        if (!in_array('post_external', $domain->bankQueueActions($payload, $this->actor), true)) {
            throw new RuleViolation('posting_not_eligible', 403);
        }
        $event = DB::table('ppl_payment_events')->where('company_id', $this->actor['company_id'])
            ->where('request_id', $payload['id'])->lockForUpdate()->first();
        if (!$event || $event->journal_id !== null) throw new RuleViolation('confirmed_event_required', 409);
        $frozen = json_decode($event->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $lines = $frozen['accountingApproval']['basis']['lines'] ?? [];
        if (!$lines) throw new RuleViolation('approved_basis_required', 409);
        $date = $frozen['paidDate'];
        if (AccountingPeriodGuard::enabled()) {
            $period = DB::table('accounting_periods')->where('month', substr($date, 0, 7));
            if ($posting) $period->lockForUpdate();
            if ($period->value('closed')) throw new RuleViolation('accounting_period_closed', 409);
        }
        $accounts = DB::table('accounts')->whereIn('account_code', array_column($lines, 'account_code'))
            ->orderBy('account_code')->lockForUpdate()->get(['account_code', 'account_name', 'coa_type', 'normal_balance'])->keyBy('account_code');
        foreach ($lines as $line) {
            if (!$accounts->has($line['account_code'])) throw new RuleViolation('approved_coa_mapping_required', 409);
        }
        $key = config('app.key');
        if (!is_string($key) || $key === '') throw new RuleViolation('financial_configuration_required', 409);
        $token = hash_hmac('sha256', json_encode([
            $this->actor['company_id'], $this->actor['id'], $payload['id'], $version, $event->id, $event->snapshot, $accounts,
        ], JSON_THROW_ON_ERROR), $key);

        return ['id' => $payload['id'], 'version' => $version, 'doc' => $frozen['doc'], 'date' => $date, 'lines' => $lines, 'token' => $token];
    }
}