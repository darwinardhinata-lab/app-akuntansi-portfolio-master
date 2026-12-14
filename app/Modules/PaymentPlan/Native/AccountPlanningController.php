<?php

namespace App\Modules\PaymentPlan\Native;

use Illuminate\Http\Request;

final class AccountPlanningController
{
    public function __invoke(Request $request, int $payment, AccountPlanning $planning)
    {
        $planning->save($request, $payment, $request->only(['funding_account', 'expense_coa', 'revision']));

        return redirect()->back()->with('success', __('payment_account_plan.saved'));
    }
}
