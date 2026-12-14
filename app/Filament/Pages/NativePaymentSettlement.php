<?php

namespace App\Filament\Pages;

use App\Modules\PaymentPlan\Native\Accounting;
use App\Modules\PaymentPlan\Native\Workflow;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

final class NativePaymentSettlement extends Page
{
    protected static ?string $slug = 'payment-settlement';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.native-payment-settlement';

    #[Locked]
    public int $batch;

    #[Locked]
    public ?int $previewPayment = null;

    public static function canAccess(): bool
    {
        return Accounting::enabled() && NativePaymentBatches::canAccess();
    }

    public function getTitle(): string
    {
        return __('payment_settlement_panel.title').' · PP-'.$this->batch;
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
        $this->batch = request()->integer('batch');
        abort_if($this->batch < 1, 404);

        if (request()->has('preview')) {
            $this->previewPayment = request()->integer('preview');
            abort_if($this->previewPayment < 1, 404);
        }
    }

    public function hydrate(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('batches')->label(__('payment_batch_panel.title'))->url(NativePaymentBatches::getUrl()),
        ];
    }

    protected function getViewData(): array
    {
        abort_unless(self::canAccess(), 403);
        $workflow = app(Workflow::class);
        $accounting = app(Accounting::class);
        $actor = $workflow->actor(request());
        $record = $workflow->getBatch($this->batch, $actor);
        $rows = $workflow->batchPayments($this->batch, $actor);
        $confirmations = DB::table('erp_payment_confirmations')->where('company_id', $actor['company'])
            ->whereIn('payment_id', $rows->pluck('payment_id'))
            ->get(['payment_id', 'confirmed_by', 'bank_reference', 'paid_date', 'amount', 'journal_id'])->keyBy('payment_id');
        $ready = Accounting::controlsEnabled() && $record->director_approved_at && $record->authorized_at;
        $payments = $rows->mapWithKeys(function (object $row) use ($record, $actor, $ready, $confirmations, $accounting): array {
            $snapshot = json_decode($row->settlement_snapshot ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            $paid = $confirmations->get($row->payment_id);
            $hasBasis = isset($snapshot['accounting']);
            return [$row->payment_id => [
                'snapshot' => $snapshot,
                'paid' => $paid,
                'canConfirm' => $ready && $hasBasis && !$paid && $accounting->canConfirmActor($record, $row, $actor),
                'canPost' => $ready && $hasBasis && $paid && !$paid->journal_id && $accounting->canPostActor($record, $row, $paid, $actor),
            ]];
        });
        $preview = $this->previewPayment === null ? null : $accounting->preview($this->batch, $this->previewPayment, $actor);

        return compact('record', 'payments', 'preview', 'ready');
    }
}
