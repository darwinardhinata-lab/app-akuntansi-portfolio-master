<?php

namespace App\Modules\PaymentPlan\Services;

use App\Models\Account;
use App\Modules\PaymentPlan\Domain\RuleViolation;
use Illuminate\Database\Eloquent\Builder;

final class SettlementExpenseAccount
{
    public static function eligible(): Builder
    {
        return Account::query()
            ->where('report_pos', 'LABA RUGI')
            ->where('normal_balance', 'DEBET')
            ->where(function (Builder $query) {
                $query->where('coa_type', 'like', 'Beban %')
                    ->orWhereIn('coa_type', ['Beban', 'Biaya', 'Cost of Goods Sold', 'Expense']);
            });
    }

    public static function forApproval(string $code): array
    {
        $account = self::eligible()->where('account_code', $code)
            ->lockForUpdate()->first(['account_code', 'coa_type', 'normal_balance', 'report_pos']);

        if (!$account) {
            throw new RuleViolation('invalid_settlement_expense_account', 422);
        }

        return $account->getAttributes();
    }
}
