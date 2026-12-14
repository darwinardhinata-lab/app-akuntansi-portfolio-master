<?php

namespace App\Filament\Pages;

use App\Models\ErpPaymentBatch;
use App\Modules\PaymentPlan\Native\Accounting;
use App\Modules\PaymentPlan\Native\BatchPreparation;
use App\Modules\PaymentPlan\Native\Workflow;
use App\Modules\PaymentPlan\Services\SettlementExpenseAccount;
use App\Support\PaymentFundingAccount;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class NativePaymentBatches extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'payment-batches';

    protected string $view = 'filament.pages.native-payment-plans';

    public static function getNavigationLabel(): string
    {
        return __('payment_batch_panel.title');
    }

    public function getTitle(): string
    {
        return __('payment_batch_panel.title');
    }

    public static function canAccess(): bool
    {
        return NativePaymentPlans::canAccess()
            && app(Workflow::class)->canViewBatches(app(Workflow::class)->actor(request()));
    }

    public function hydrate(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('paymentPlans')->label(__('erp.payment_plan'))->url(NativePaymentPlans::getUrl()),
            Action::make('createBatch')->label(__('payment_batch_panel.prepare'))
                ->visible(fn (): bool => app(Workflow::class)->canMake($this->actor()))
                ->schema(fn (): array => $this->batchForm())
                ->modalWidth('5xl')
                ->action(fn (array $data, Action $action) => $this->createBatch($data, $action)),
        ];
    }

    public function table(Table $table): Table
    {
        $actor = $this->actor();

        return $table->query(ErpPaymentBatch::query()->where('company_id', $actor['company']))->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('id')->label(__('payment_batch_panel.number'))
                    ->formatStateUsing(fn ($state): string => 'PP-'.$state),
                TextColumn::make('business_date')->label(__('payment_batch_panel.business_date'))->date()->sortable(),
                TextColumn::make('funding_account')->label(__('payment_account_plan.funding'))
                    ->formatStateUsing(fn (string $state): string => Workflow::PLANNING_BANKS[$state] ?? $state),
                TextColumn::make('stage')->label(__('erp.payment_status_label'))->badge()
                    ->state(fn (ErpPaymentBatch $record): string => $this->stageLabel($record)),
            ])
            ->recordActions([
                Action::make('review')->label(__('payment_batch_panel.review'))
                    ->modal()->modalContent(fn (ErpPaymentBatch $record): View => $this->review($record))
                    ->modalSubmitAction(false),
                $this->decision('approve', Workflow::DIRECTOR, false),
                $this->decision('authorize', Workflow::GM, true),
                Action::make('print')->label(__('payment_batch_panel.print'))->openUrlInNewTab()
                    ->url(fn (ErpPaymentBatch $record): string => route('payment.erp.batch', ['batch' => $record->getKey(), 'print' => 1])),
                Action::make('settlement')->label(__('payment_settlement_panel.title'))
                    ->visible(fn (ErpPaymentBatch $record): bool => Accounting::enabled() && (bool) $record->authorized_at)
                    ->url(fn (ErpPaymentBatch $record): string => NativePaymentSettlement::getUrl(['batch' => $record->getKey()])),
                Action::make('operational')->label(__('payment_plan_panel.operational_workflow'))
                    ->url(fn (ErpPaymentBatch $record): string => route('payment.erp.batch', $record->getKey())),
            ]);
    }

    private function batchForm(): array
    {
        $actor = $this->actor();
        if (!app(Workflow::class)->canMake($actor)) {
            return [];
        }

        $candidates = app(BatchPreparation::class)->candidates($actor);
        $plans = app(Workflow::class)->visible($actor)->whereIn('payment_id', (clone $candidates)->select('id_payment'))
            ->where(fn ($query) => $query->whereNull('planned_funding_account')->orWhere('planned_funding_account', Workflow::BATCH_BANK))
            ->pluck('planned_expense_coa', 'payment_id');
        $payments = $candidates->get(['id_payment', 'no_transaksi', 'penerima_pj', 'nominal'])
            ->whereIn('id_payment', $plans->keys())
            ->mapWithKeys(fn ($payment): array => [$payment->id_payment => $payment->no_transaksi.' · '
                .$payment->penerima_pj.' · Rp'.number_format((float) $payment->nominal, 2, ',', '.')])->all();
        $expenses = Accounting::enabled()
            ? SettlementExpenseAccount::eligible()->orderBy('account_code')->get(['account_code', 'account_name'])
                ->mapWithKeys(fn ($account): array => [$account->account_code => $account->account_code.' · '.$account->account_name])->all()
            : [];
        $accounts = PaymentFundingAccount::options()->where('account_code', Workflow::BATCH_BANK)
            ->pluck('account_name', 'account_code')->all();

        return [
            DatePicker::make('business_date')->label(__('payment_batch_panel.business_date'))
                ->default(now('Asia/Jakarta')->toDateString())->required(),
            Select::make('funding_account')->label(__('payment_account_plan.funding'))->options($accounts)->required(),
            Repeater::make('lines')->label(__('payment_batch_panel.requests'))->schema([
                Select::make('payment_id')->label(__('erp.no_pp_caps'))->options($payments)->searchable()->live()
                    ->afterStateUpdated(fn ($state, $set) => $set('expense_coa', $plans->get($state ?? '')))
                    ->disableOptionsWhenSelectedInSiblingRepeaterItems()->required(),
                TextInput::make('recipient_bank')->label(__('payment_batch_panel.recipient_bank'))->maxLength(100),
                Select::make('expense_coa')->label(__('payment_account_plan.expense'))->options($expenses)->searchable()
                    ->visible(fn (): bool => Accounting::enabled()),
                Checkbox::make('direct_operating_expense')->label(__('payment_batch_panel.direct_expense'))
                    ->visible(fn (): bool => Accounting::enabled())->accepted(fn (): bool => Accounting::enabled()),
            ])->columns(2)->minItems(1)->maxItems(50)->reorderable(false),
        ];
    }

    private function createBatch(array $data, Action $action): void
    {
        $actor = $this->actor();
        abort_unless(app(Workflow::class)->canMake($actor), 403);
        $payload = [
            'business_date' => $data['business_date'],
            'funding_account' => (string) $data['funding_account'],
            'payments' => [], 'recipient_bank' => [], 'expense_coa' => [], 'direct_operating_expense' => [],
        ];
        foreach ($data['lines'] as $line) {
            $id = $line['payment_id'];
            $payload['payments'][] = $id;
            $payload['recipient_bank'][$id] = $line['recipient_bank'] ?? null;
            $payload['expense_coa'][$id] = isset($line['expense_coa']) ? (string) $line['expense_coa'] : null;
            if ($line['direct_operating_expense'] ?? false) {
                $payload['direct_operating_expense'][$id] = '1';
            }
        }

        try {
            $id = app(BatchPreparation::class)->create(request(), $payload);
        } catch (ValidationException $error) {
            Notification::make()->danger()->title($error->validator->errors()->first())->send();
            $action->halt();
        }

        Notification::make()->success()->title(__('payment_batch_panel.created', ['id' => $id]))->send();
    }

    private function decision(string $name, string $role, bool $authorize): Action
    {
        return Action::make($name)->label(__('payment_batch_panel.'.$name))->color('primary')
            ->visible(function (ErpPaymentBatch $record) use ($role, $authorize): bool {
                $actor = $this->actor();

                return in_array($role, $actor['roles'], true) && !$record->authorized_at
                    && (bool) $record->director_approved_at === $authorize
                    && $actor['id'] !== (int) $record->maker_id
                    && (!$authorize || $actor['id'] !== (int) $record->director_id);
            })
            ->modal()->modalContent(fn (ErpPaymentBatch $record): View => $this->review($record))
            ->modalSubmitActionLabel(__('payment_batch_panel.'.$name))
            ->action(function (ErpPaymentBatch $record) use ($authorize): void {
                app(Workflow::class)->approveBatch((int) $record->getKey(), $this->actor(), $authorize);
                Notification::make()->success()->title(__('payment_batch_panel.saved'))->send();
            });
    }

    private function review(ErpPaymentBatch $batch): View
    {
        $workflow = app(Workflow::class);
        $actor = $this->actor();
        $record = $workflow->getBatch((int) $batch->getKey(), $actor);
        $payments = $workflow->batchPayments((int) $batch->getKey(), $actor)
            ->map(fn ($row): array => json_decode($row->settlement_snapshot, true, 512, JSON_THROW_ON_ERROR));
        $balances = $record->bank_balance_snapshot ? json_decode($record->bank_balance_snapshot, true, 512, JSON_THROW_ON_ERROR) : [];
        $total = $payments->reduce(fn (string $sum, array $payment): string => bcadd($sum, $payment['amount'], 2), '0.00');

        return view('filament.pages.native-payment-batch-review', compact('record', 'payments', 'balances', 'total'));
    }

    private function actor(): array
    {
        abort_unless(self::canAccess(), 403);

        return app(Workflow::class)->actor(request());
    }

    private function stageLabel(ErpPaymentBatch $record): string
    {
        $key = $record->authorized_at ? 'authorized' : ($record->director_approved_at ? 'gm' : 'director');

        return __('payment_plan_panel.'.$key);
    }
}
