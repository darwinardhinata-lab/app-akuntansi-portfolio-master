<?php

use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    \App\Providers\VendorEntryServiceProvider::class,
    \App\Providers\Filament\ErpPanelProvider::class,
];
