<span class="badge bg-light text-dark border">{{ __('payment_plan_panel.'.\App\Modules\PaymentPlan\Native\Workflow::stageKey($item, $stage)) }}</span>
@if($stage && ! $stage->request_approval_required)
    <div class="small text-muted">{{ __('payment_initial_approval.skipped') }}</div>
@endif
@if($stage?->decision_note)
    <div class="small text-wrap">{{ $stage->decision_note }}</div>
@endif
