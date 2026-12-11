<?php

namespace App\Providers;

use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

final class VendorEntryServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        View::composer('layouts.app', static function (BladeView $layout): void {
            $layout->getFactory()->startPush('scripts', view('helper_code.navigation_label')->render());
        });

        View::composer('payment_plan.create', static function (BladeView $paymentForm): void {
            $paymentForm->getFactory()->startPush('scripts', view('payment_plan.vendor_entry')->render());
        });
    }
}
