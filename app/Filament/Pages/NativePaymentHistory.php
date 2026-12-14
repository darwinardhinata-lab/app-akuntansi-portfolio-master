<?php

namespace App\Filament\Pages;

use App\Models\PaymentPlan;
use App\Modules\PaymentPlan\Native\Workflow;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

final class NativePaymentHistory extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'payment-history';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.native-payment-plans';

    public static function canAccess(): bool
    {
        return NativePaymentPlans::canAccess();
    }

    public function getTitle(): string
    {
        return __('payment_plan_panel.history');
    }

    public function hydrate(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('paymentPlans')->label(__('erp.payment_plan'))->url(NativePaymentPlans::getUrl(panel: 'erp'))];
    }

    public function table(Table $table): Table
    {
        abort_unless(self::canAccess(), 403);
        $workflow = app(Workflow::class);

        return $table->query($workflow->legacyVisible(PaymentPlan::query()->with('divisi'), $workflow->actor(request())))
            ->defaultSort('id_payment', 'desc')
            ->columns([
                TextColumn::make('no_transaksi')->label(__('erp.no_pp_caps'))->searchable(),
                TextColumn::make('tgl_pengajuan')->label(__('erp.date'))->date()->sortable(),
                TextColumn::make('kategori_payment')->label(__('erp.payment_category'))->searchable(),
                TextColumn::make('vendor_toko')->label(__('erp.supplier_store'))->searchable(),
                TextColumn::make('divisi.nama_divisi')->label(__('erp.division_label')),
                TextColumn::make('keterangan')->label(__('erp.description'))->searchable()->wrap(),
                TextColumn::make('nominal')->label(__('erp.submission_rp'))->money('IDR'),
                TextColumn::make('status_payment')->label(__('erp.payment_status_label'))->badge(),
            ]);
    }
}
