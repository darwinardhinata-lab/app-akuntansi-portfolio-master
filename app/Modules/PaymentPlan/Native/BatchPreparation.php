<?php

namespace App\Modules\PaymentPlan\Native;

use App\Models\PaymentPlan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class BatchPreparation
{
    public function __construct(private readonly Workflow $workflow) {}

    public function candidates(array $actor): Builder
    {
        abort_unless($this->workflow->canMake($actor), 403);
        $ready = $this->workflow->stage($this->workflow->visible($actor), 'ready')
            ->where('requester_id', '<>', $actor['id'])
            ->where(fn ($query) => $query->whereNull('request_director_id')->orWhere('request_director_id', '<>', $actor['id']))
            ->select('payment_id');

        return PaymentPlan::query()->whereIn('id_payment', $ready)->where('status_payment', 'PENGAJUAN');
    }

    public function create(Request $request, array $input): int
    {
        $actor = $this->workflow->actor($request);
        $input = Validator::make($input, [
            'payments' => 'required|array|min:1|max:50', 'payments.*' => 'integer|distinct',
            'funding_account' => 'required|string|max:30', 'business_date' => 'required|date_format:Y-m-d',
            'recipient_bank' => 'sometimes|array', 'recipient_bank.*' => 'nullable|string|max:100',
            'expense_coa' => 'sometimes|array', 'expense_coa.*' => 'nullable|string|max:50',
            'direct_operating_expense' => 'sometimes|array', 'direct_operating_expense.*' => 'in:1',
        ])->validate();
        return $this->workflow->batch($input['payments'], $actor, $input['funding_account'], $input['business_date'],
            $input['recipient_bank'] ?? [], $input['expense_coa'] ?? [], $input['direct_operating_expense'] ?? []);
    }
}
