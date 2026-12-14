<?php

namespace App\Filament\Pages;

use App\Models\PaymentPlan;
use App\Modules\PaymentPlan\Native\AccountPlanning;
use App\Modules\PaymentPlan\Native\HistoryArchive;
use App\Modules\PaymentPlan\Native\Workflow;
use App\Modules\PaymentPlan\Services\SettlementExpenseAccount;
use App\Support\ErpPanelAccess;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class NativePaymentPlans extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'payment-plans';

    protected string $view = 'filament.pages.native-payment-plans';

    public static function getNavigationLabel(): string
    {
        return __('erp.payment_plan');
    }

    public function getTitle(): string
    {
        return __('erp.payment_plan');
    }

    public static function canAccess(): bool
    {
        if (!Workflow::enabled() || !app(ErpPanelAccess::class)->allows(request(), auth()->user())) {
            return false;
        }

        try {
            app(Workflow::class)->actor(request());

            return true;
        } catch (HttpException) {
            return false;
        }
    }

    public function hydrate(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    protected function getHeaderActions(): array
    {
        $workflow = app(Workflow::class);
        $actor = $workflow->actor(request());
        $canSubmit = $workflow->canSubmit($actor);

        return [
            Action::make('create')->label(__('erp.create_manual_btn'))->visible($canSubmit)
                ->url(NativePaymentTools::getUrl(['tool' => 'request'])),
            Action::make('import')->label(__('erp.import_csv_btn'))->visible($canSubmit)
                ->url(NativePaymentTools::getUrl(['tool' => 'import'])),
            ActionGroup::make([
                Action::make('quickCash')->label(__('erp.kas_bank_export'))->url(route('payment.erp.export', 'kas-bank')),
                Action::make('quickWorklist')->label(__('erp.worklist_manual_ap_dp_deposit'))->url(route('payment.erp.export', 'worklist')),
                Action::make('filteredCash')->label(__('erp.cash_bank_custom_filter'))->url(fn () => $this->exportUrl('kas-bank')),
                Action::make('filteredWorklist')->label(__('erp.worklist_manual_custom_filter'))->url(fn () => $this->exportUrl('worklist')),
            ])->label(__('erp.export_btn'))->button(),
            ActionGroup::make([
                Action::make('erpHistory')->label(__('payment_plan_panel.history'))->url(NativePaymentHistory::getUrl()),
                Action::make('archive')->label(__('payment_archive.title'))
                    ->visible(HistoryArchive::availableFor($actor))->url(NativePaymentTools::getUrl(['tool' => 'archive'])),
            ])->label(__('payment_plan_panel.history_menu'))->button(),
            Action::make('operationalWorkflow')->label(__('payment_plan_panel.operational_workflow'))
                ->url(route('payment.index')),
        ];
    }

    private function exportUrl(string $flow): string
    {
        $stage = $this->getTableFilterState('workflow_stage')['value'] ?? null;

        return route('payment.erp.export', [
            'flow' => $flow,
            'all' => 1,
            'search' => $this->getTableSearch(),
            'status_payment' => $stage,
        ]);
    }

    public function table(Table $table): Table
    {
        abort_unless(self::canAccess(), 403);
        $workflow = app(Workflow::class);
        $actor = $workflow->actor(request());

        return $table->query($this->records($workflow, $actor))
            ->defaultSort('transaksi_payment_plan.id_payment', 'desc')
            ->columns([
                TextColumn::make('no_transaksi')->label(__('erp.no_pp_caps'))->searchable(),
                TextColumn::make('tgl_pengajuan')->label(__('erp.date'))->date()->sortable(),
                TextColumn::make('kategori_payment')->label(__('erp.payment_category')),
                TextColumn::make('vendor_toko')->label(__('erp.supplier_store'))->searchable(),
                TextColumn::make('divisi.nama_divisi')->label(__('erp.division_label')),
                TextColumn::make('keterangan')->label(__('erp.description'))->searchable()->limit(75)->wrap(),
                TextColumn::make('nominal')->label(__('erp.submission_rp'))->money('IDR'),
                TextColumn::make('nominal_aktual')->label(__('erp.actual_rp'))->money('IDR')->placeholder('—'),
                TextColumn::make('status_payment')->label(__('erp.payment_status_label'))->badge()
                    ->formatStateUsing(fn (PaymentPlan $record): string => __('payment_plan_panel.'.Workflow::stageKey($record, $record)))
                    ->description(fn (PaymentPlan $record): ?string => $record->decision_note ?: (
                        $record->request_approval_required ? null : __('payment_initial_approval.skipped')
                    )),
                TextColumn::make('funding_account')->label(__('payment_account_plan.funding'))
                    ->state(fn (PaymentPlan $record): ?string => $this->fundingLabel($record))->placeholder('—'),
                TextColumn::make('planned_expense_coa')->label(__('payment_account_plan.expense'))
                    ->state(fn (PaymentPlan $record): ?string => $this->expenseCode($record))->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('workflow_stage')->label(__('erp.payment_status_label'))
                    ->options($this->stageOptions())
                    ->query(function (Builder $query, array $data) use ($workflow, $actor): void {
                        $value = $data['value'] ?? null;
                        if (is_string($value) && ($value === 'posted' || isset(Workflow::STAGES[$value]))) {
                            $query->whereIn('transaksi_payment_plan.id_payment',
                                $workflow->stage($workflow->visible($actor), $value)->select('payment_id'));
                        }
                    }),
            ])
            ->recordActions([
                $this->planAccounts($actor),
                $this->requestDecision($workflow, $actor),
                ActionGroup::make([
                    Action::make('attachments')->label(__('payment_plan_form.attachments'))
                        ->url(fn (PaymentPlan $record): string => NativePaymentTools::getUrl(['tool' => 'documents', 'payment' => $record->id_payment])),
                    Action::make('printRequest')->label(__('payment_plan_panel.print_request'))
                        ->url(fn (PaymentPlan $record): string => route('payment.erp.print', [$record->id_payment, 'request']), shouldOpenInNewTab: true),
                    Action::make('printSettlement')->label(__('payment_plan_panel.print_settlement'))
                        ->visible(fn (PaymentPlan $record): bool => $workflow->canViewBatches($actor)
                            && $record->batch_id && $record->settlement_snapshot)
                        ->url(fn (PaymentPlan $record): string => route('payment.erp.print', [$record->id_payment, 'settlement']), shouldOpenInNewTab: true),
                ])->label(__('payment_plan_panel.documents'))->button(),
                Action::make('settlement')->label(__('payment_settlement_panel.title'))
                    ->visible(fn (PaymentPlan $record): bool => NativePaymentSettlement::canAccess() && (bool) $record->authorized_at)
                    ->url(fn (PaymentPlan $record): string => NativePaymentSettlement::getUrl(['batch' => $record->batch_id])),
            ]);
    }

    private function records(Workflow $workflow, array $actor): Builder
    {
        return PaymentPlan::query()->with('divisi')
            ->whereIn('transaksi_payment_plan.id_payment', $workflow->visible($actor)->select('payment_id'))
            ->join('erp_payment_workflows as stage', 'stage.payment_id', '=', 'transaksi_payment_plan.id_payment')
            ->leftJoin('erp_payment_batches as batch', 'batch.id', '=', 'stage.batch_id')
            ->select(['transaksi_payment_plan.*', 'stage.requester_id', 'stage.request_director_id',
                'stage.batch_id', 'stage.request_status', 'stage.request_fingerprint',
                'stage.request_approval_required', 'stage.decision_note',
                'stage.planned_funding_account', 'stage.planned_expense_coa', 'stage.settlement_snapshot',
                'batch.funding_account', 'batch.director_approved_at', 'batch.authorized_at']);
    }

    private function planAccounts(array $actor): Action
    {
        $banks = Workflow::PLANNING_BANKS;
        $banks['111202'] .= ' · '.__('payment_account_plan.usd_planning');

        return Action::make('planAccounts')->label(__('payment_plan_panel.plan_accounts'))
            ->visible(fn (PaymentPlan $record): bool =>
                Workflow::isAccountPlanner($record, $actor) && Workflow::canPlanAccounts($record, $record))
            ->fillForm(fn (PaymentPlan $record): array => [
                'funding_account' => $record->planned_funding_account,
                'expense_coa' => $record->planned_expense_coa,
                'revision' => Workflow::accountPlanRevision($record),
            ])
            ->schema([
                Select::make('funding_account')->label(__('payment_account_plan.funding'))->options($banks)
                    ->dehydrateStateUsing(fn (string|int|null $state): ?string => $state === null ? null : (string) $state)->required(),
                Select::make('expense_coa')->label(__('payment_account_plan.expense'))
                    ->options(fn (): array => SettlementExpenseAccount::eligible()->orderBy('account_code')
                        ->get(['account_code', 'account_name'])
                        ->mapWithKeys(fn ($account): array => [$account->account_code => $account->account_code.' · '.$account->account_name])->all())
                    ->searchable()->dehydrateStateUsing(fn (string|int|null $state): ?string => $state === null ? null : (string) $state)->required(),
                Hidden::make('revision')->required(),
            ])
            ->modalSubmitActionLabel(__('payment_account_plan.save'))
            ->action(function (PaymentPlan $record, array $data): void {
                abort_unless(self::canAccess(), 403);
                app(AccountPlanning::class)->save(request(), (int) $record->getKey(), $data);
                Notification::make()->success()->title(__('payment_account_plan.saved'))->send();
            });
    }

    private function fundingLabel(PaymentPlan $record): ?string
    {
        $bank = $record->funding_account ?? $record->planned_funding_account;

        return Workflow::PLANNING_BANKS[$bank] ?? $bank;
    }

    private function expenseCode(PaymentPlan $record): ?string
    {
        $snapshot = $record->settlement_snapshot ? json_decode($record->settlement_snapshot, true) : [];

        return $snapshot['accounting']['expense']['account_code'] ?? $snapshot['plannedExpense']
            ?? $record->planned_expense_coa ?? $record->id_akun;
    }

    private function stageOptions(): array
    {
        return collect(array_keys(Workflow::STAGES))->push('posted')
            ->mapWithKeys(fn (string $key): array => [$key => __('payment_plan_panel.'.$key)])->all();
    }

    private function requestDecision(Workflow $workflow, array $actor): Action
    {
        return Action::make('requestDecision')->label(__('payment_plan_panel.review_request'))
            ->visible(fn (PaymentPlan $record): bool => Workflow::mayDecideRequest($record, $actor))
            ->schema([
                Select::make('decision')->label(__('payment_plan_panel.request_decision'))->options([
                    'approve' => __('payment_plan_panel.approve_request'),
                    'reject' => __('payment_plan_panel.reject_request'),
                ])->required()->in(['approve', 'reject'])->live(),
                Textarea::make('note')->label(__('payment_plan_panel.request_note'))->maxLength(500)
                    ->requiredIf('decision', 'reject'),
            ])
            ->action(function (PaymentPlan $record, array $data) use ($workflow): void {
                abort_unless(self::canAccess(), 403);
                $workflow->decideRequest((int) $record->getKey(), $workflow->actor(request()),
                    $data['decision'] === 'approve', $data['note'] ?? null);
                Notification::make()->success()->title(__('payment_plan_panel.decision_saved'))->send();
            });
    }
}
