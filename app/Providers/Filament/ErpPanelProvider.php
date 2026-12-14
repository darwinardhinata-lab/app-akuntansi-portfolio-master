<?php

namespace App\Providers\Filament;

use App\Http\Middleware\EnsureErpPanelAccess;
use Filament\Navigation\NavigationBuilder;
use Filament\Panel;
use Filament\PanelProvider;

final class ErpPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        if (config('platform.finance_focus_navigation')) {
            $panel->navigation(function (NavigationBuilder $builder): NavigationBuilder {
                $pages = [
                    \Filament\Pages\Dashboard::class,
                    \App\Filament\Pages\NativePaymentPlans::class,
                    \App\Filament\Pages\NativePaymentBatches::class,
                    \App\Filament\Pages\BankPayments::class,
                    \App\Filament\Pages\ApReconciliationQueue::class,
                    \App\Filament\Pages\GeneralLedger::class,
                ];

                return $builder->items(collect($pages)
                    ->filter(fn (string $page) => $page::shouldRegisterNavigation() && $page::canAccess())
                    ->flatMap(fn (string $page) => $page::getNavigationItems())
                    ->all());
            });
        }

        return $panel->id('erp')->path('erp-panel')->authGuard('web')
            // Legacy layouts disable global injection; reactive ERP pages still need Livewire.
            ->renderHook(\Filament\View\PanelsRenderHook::SCRIPTS_AFTER,
                fn () => new \Illuminate\Support\HtmlString(\Illuminate\Support\Facades\Blade::render('@livewireScripts')))
            ->resources([\App\Filament\Resources\DivisionResource::class, \App\Filament\Resources\AuxiliaryMaterialResource::class, \App\Filament\Resources\PartyResource::class, \App\Filament\Resources\YarnResource::class, \App\Filament\Resources\FabricResource::class])
            ->widgets(config('platform.finance_focus_navigation') ? [] : [\App\Filament\Widgets\DivisionOverview::class])
            ->pages([\Filament\Pages\Dashboard::class, \App\Filament\Pages\NativePaymentPlans::class, \App\Filament\Pages\NativePaymentTools::class, \App\Filament\Pages\NativePaymentHistory::class, \App\Filament\Pages\NativePaymentBatches::class, \App\Filament\Pages\NativePaymentSettlement::class, \App\Filament\Pages\ApReconciliationQueue::class, \App\Filament\Pages\BankPayments::class, \App\Filament\Pages\GeneralLedger::class])
            ->middleware([
                \Illuminate\Cookie\Middleware\EncryptCookies::class,
                \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
                \Illuminate\Session\Middleware\StartSession::class,
                \App\Http\Middleware\SetLocaleMiddleware::class,
                \Illuminate\View\Middleware\ShareErrorsFromSession::class,
                \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
                \Illuminate\Routing\Middleware\SubstituteBindings::class,
                \Filament\Http\Middleware\DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([EnsureErpPanelAccess::class], isPersistent: true);
    }
}