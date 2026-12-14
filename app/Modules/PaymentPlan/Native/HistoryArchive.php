<?php

namespace App\Modules\PaymentPlan\Native;

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

final class HistoryArchive
{
    private const MATCH_LABELS = ['journal_credit', 'journal_date', 'candidate_credit', 'candidate', 'pending'];

    public static function availableFor(array $actor): bool
    {
        return is_string(config('payment_plan_archive.snapshot'))
            && config('payment_plan_archive.snapshot') !== ''
            && array_intersect($actor['roles'], [
                Workflow::FINANCE, Workflow::FINANCE_MANAGER, Workflow::DIRECTOR,
                Workflow::GM, Workflow::ACCOUNTANT,
            ]) !== [];
    }

    /** Snapshot rows are source values. There is no financial write path. */
    public function rows(): Collection
    {
        $compressed = base64_decode((string) config('payment_plan_archive.snapshot'), true);
        $json = $compressed !== false ? @gzdecode($compressed, 262144) : false;
        $rows = $json !== false ? json_decode($json, true) : null;

        abort_unless(is_array($rows) && array_is_list($rows) && $rows !== [], 503);

        return collect($rows)->map(static function ($row): array {
            abort_unless(is_array($row) && array_is_list($row) && count($row) === 9, 503);
            [$reference, $date, $coa, $amount, $idr, $paidDate, $transfer, $match, $repetitions] = $row;
            abort_unless(
                is_string($reference) && $reference !== '' && ($date === null || is_string($date))
                && is_string($coa) && is_string($amount) && is_bool($idr) && is_bool($paidDate)
                && is_bool($transfer) && in_array($match, self::MATCH_LABELS, true)
                && is_int($repetitions) && $repetitions >= 1,
                503
            );

            return compact('reference', 'date', 'coa', 'amount', 'idr', 'paidDate', 'transfer', 'match', 'repetitions');
        })->values();
    }

    public function __invoke(Request $request, Workflow $workflow): mixed
    {
        return response()->view('payment_plan.history_archive', $this->viewData($request, $workflow))
            ->header('Cache-Control', 'private, no-store');
    }

    public function viewData(Request $request, Workflow $workflow): array
    {
        $actor = $workflow->actor($request);
        abort_unless(self::availableFor($actor), 404);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $search = trim($filters['search'] ?? '');
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        $page = (int) ($filters['page'] ?? 1);
        $snapshot = $this->rows();

        $filtered = $snapshot->filter(static function (array $row) use ($search, $from, $to): bool {
            if (($from !== null || $to !== null) && $row['date'] === null) {
                return false;
            }

            return ($from === null || $row['date'] >= $from)
                && ($to === null || $row['date'] <= $to)
                && ($search === '' || mb_stripos(implode(' ', [$row['reference'], $row['coa'], $row['amount']]), $search) !== false);
        });

        $archive = new LengthAwarePaginator(
            $filtered->forPage($page, 25), $filtered->count(), 25, $page,
            ['path' => $request->url(), 'query' => $request->only(['search', 'from', 'to'])]
        );

        return [
            'archive' => $archive, 'snapshotCount' => $snapshot->count(),
            'search' => $search, 'from' => $from, 'to' => $to,
        ];
    }
}
