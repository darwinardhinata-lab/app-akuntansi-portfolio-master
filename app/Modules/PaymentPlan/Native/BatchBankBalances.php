<?php

namespace App\Modules\PaymentPlan\Native;

use App\Modules\Currency\Services\ExchangeRateNotFound;
use App\Modules\Currency\Services\ExchangeRateService;
use App\Modules\Currency\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

final class BatchBankBalances
{
    public const ACCOUNTS = [
        '111103' => ['name' => 'Mandiri IDR 3', 'currency' => 'IDR'],
        '111202' => ['name' => 'Mandiri USD 2', 'currency' => 'USD'],
    ];

    public function snapshot(int $company, string $date, string $funding, string $total): array
    {
        $balances = [];
        $unusable = [];
        $lines = DB::table('journal_details as d')->join('journal_headers as h', 'h.journal_id', '=', 'd.journal_id')
            ->whereIn('d.account_code', array_keys(self::ACCOUNTS))->whereDate('h.transaction_date', '<=', $date)
            ->select('d.account_code', 'd.position', 'd.currency_code', 'd.amount', 'd.amount_txn')->cursor();

        foreach ($lines as $line) {
            $code = $line->account_code;
            $currency = self::ACCOUNTS[$code]['currency'];
            $amount = $currency === 'USD' ? $line->amount_txn : $line->amount;
            if ($line->currency_code !== $currency || $amount === null || ! in_array($line->position, ['DEBET', 'KREDIT'], true)) {
                $unusable[$code] = true;
                continue;
            }
            $balance = $balances[$code] ?? '0.0000';
            $balances[$code] = $line->position === 'DEBET'
                ? bcadd($balance, (string) $amount, 4) : bcsub($balance, (string) $amount, 4);
        }

        try {
            $quote = app(ExchangeRateService::class)->lookup('USD', Carbon::parse($date), 'SPOT', $company);
        } catch (ExchangeRateNotFound) {
            $quote = null;
        }

        $rows = [];
        foreach (self::ACCOUNTS as $code => $account) {
            $before = isset($unusable[$code]) ? null : ($balances[$code] ?? null);
            // The ERP-native workflow currently creates IDR batches only.
            $planned = (string) $code === $funding && $account['currency'] === 'IDR' ? $total : '0.00';
            $after = $before === null ? null : bcsub($before, $planned, 4);
            $isUsd = $account['currency'] === 'USD';
            $rows[$code] = $account + [
                'before' => $before, 'planned' => $planned, 'after' => $after,
                'rate' => $isUsd ? ($quote['rate'] ?? null) : null,
                'rate_source' => $isUsd ? ($quote['source'] ?? null) : null,
                'equivalent' => $after === null ? null
                    : ($isUsd ? ($quote ? Money::convert($after, (string) $quote['rate']) : null) : $after),
            ];
        }

        return $rows;
    }
}
