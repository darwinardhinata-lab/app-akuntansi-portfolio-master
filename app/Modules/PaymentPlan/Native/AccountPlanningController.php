<?php

namespace App\Modules\PaymentPlan\Native;

use App\Models\Account;
use App\Models\PaymentPlan;
use App\Models\SystemLog;
use App\Modules\PaymentPlan\Domain\RuleViolation;
use App\Modules\PaymentPlan\Services\SettlementExpenseAccount;
use App\Support\PaymentPlanProtection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AccountPlanningController
{
    public function __construct(private readonly Workflow $workflow) {}

    public function __invoke(Request $request, int $payment)
    {
        $actor = $this->workflow->actor($request);
        abort_unless($this->workflow->canMake($actor), 403);
        $data = $request->validate([
            'funding_account' => ['required', 'string', Rule::in(array_keys(Workflow::PLANNING_BANKS))],
            'expense_coa' => 'required|string|max:50',
            'revision' => 'required|string|size:64',
        ]);

        DB::transaction(function () use ($actor, $data, $payment): void {
            $row = $this->workflow->visible($actor)->where('payment_id', $payment)->lockForUpdate()->firstOrFail();
            abort_unless(Workflow::isAccountPlanner($row, $actor), 403);
            $source = PaymentPlan::query()->lockForUpdate()->findOrFail($payment);
            abort_unless(Workflow::canPlanAccounts($source, $row) && !PaymentPlanProtection::hasJournal($source)
                && hash_equals(Workflow::accountPlanRevision($row), $data['revision']), 409);

            $available = Account::query()->where('account_code', $data['funding_account'])
                ->where('coa_type', 'Cash & Bank')->where('normal_balance', 'DEBET')->where('report_pos', 'NERACA')
                ->lockForUpdate()->first();
            if (!$available) {
                throw ValidationException::withMessages(['funding_account' => __('payment_account_plan.bank_unavailable')]);
            }
            try {
                SettlementExpenseAccount::forApproval($data['expense_coa']);
            } catch (RuleViolation) {
                throw ValidationException::withMessages(['expense_coa' => __('payment_account_plan.expense_unavailable')]);
            }

            DB::table('erp_payment_workflows')->where('payment_id', $payment)->update([
                'planned_funding_account' => $data['funding_account'],
                'planned_expense_coa' => $data['expense_coa'],
                'updated_at' => now(),
            ]);
            SystemLog::record('UPDATE', 'Payment Plan', 'Menetapkan rencana COA untuk '.$source->no_transaksi);
        }, 3);

        return redirect()->back()->with('success', __('payment_account_plan.saved'));
    }
}
