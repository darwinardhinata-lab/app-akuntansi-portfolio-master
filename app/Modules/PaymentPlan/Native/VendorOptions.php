<?php

namespace App\Modules\PaymentPlan\Native;

use App\Models\HelperCode;
use App\Models\PurchaseBill;
use App\Models\PurchaseOrder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class VendorOptions
{
    /** The master supplies Vendor records. Purchase references also supply legacy names. */
    public function forManual(): Collection
    {
        $vendors = HelperCode::where('normal_balance', HelperCode::PARTY_BALANCES['vendor'])
            ->select('entity_name')->distinct()->pluck('entity_name');

        foreach ([PurchaseBill::class, PurchaseOrder::class] as $model) {
            $columns = Schema::getColumnListing((new $model)->getTable());
            foreach (array_intersect(['vendor_name', 'contact_name'], $columns) as $column) {
                $vendors = $vendors->merge($model::whereNotNull($column)
                    ->select($column)->distinct()->orderBy($column)->limit(20)->pluck($column));
            }
        }

        return $vendors->map(fn ($vendor) => trim((string) $vendor))
            ->filter(fn ($vendor) => $vendor !== '')
            ->unique(fn ($vendor) => mb_strtolower($vendor))
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)->values();
    }
}
