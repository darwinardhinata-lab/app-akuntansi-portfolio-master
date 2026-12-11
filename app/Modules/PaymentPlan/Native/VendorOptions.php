<?php

namespace App\Modules\PaymentPlan\Native;

use App\Models\HelperCode;
use App\Models\PurchaseBill;
use App\Models\PurchaseOrder;
use Illuminate\Support\Collection;

final class VendorOptions
{
    /** The master supplies Vendor records. Purchase references also supply legacy names. */
    public function forManual(): Collection
    {
        $vendors = HelperCode::where('normal_balance', HelperCode::PARTY_BALANCES['vendor'])
            ->select('entity_name')->distinct()->pluck('entity_name');

        foreach ([PurchaseBill::class, PurchaseOrder::class] as $model) {
            $vendors = $vendors->merge($model::whereNotNull('contact_name')
                ->select('contact_name')->distinct()->orderBy('contact_name')->limit(20)->pluck('contact_name'));
        }

        return $vendors->map(fn ($vendor) => trim((string) $vendor))
            ->filter(fn ($vendor) => $vendor !== '')
            ->unique(fn ($vendor) => mb_strtolower($vendor))
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)->values();
    }
}
