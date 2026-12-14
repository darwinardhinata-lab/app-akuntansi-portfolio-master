<?php

namespace App\Filament\Pages;

use App\Http\Controllers\PaymentPlanController;
use App\Modules\PaymentPlan\Native\Controller;
use App\Modules\PaymentPlan\Native\HistoryArchive;
use App\Modules\PaymentPlan\Native\Workflow;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;

final class NativePaymentTools extends Page
{
    private const TITLES = [
        'request' => 'erp.create_manual_btn',
        'documents' => 'payment_plan_form.attachments',
        'import' => 'erp.import_csv_payment_plan',
        'archive' => 'payment_archive.title',
    ];

    protected static ?string $slug = 'payment-tools/{tool}';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.native-payment-tools';

    #[Locked]
    public string $tool;

    #[Locked]
    public int $paymentId;

    public static function canAccess(): bool
    {
        return NativePaymentPlans::canAccess();
    }

    public function mount(string $tool): void
    {
        abort_unless(isset(self::TITLES[$tool]), 404);
        $this->tool = $tool;
        $this->paymentId = request()->integer('payment');
    }

    public function getTitle(): string
    {
        return __(self::TITLES[$this->tool]);
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('paymentPlans')->label(__('erp.payment_plan'))->url(NativePaymentPlans::getUrl(panel: 'erp'))];
    }

    protected function getViewData(): array
    {
        abort_unless(self::canAccess(), 403);
        $workflow = app(Workflow::class);
        $actor = $workflow->actor(request());
        $back = NativePaymentPlans::getUrl(panel: 'erp');

        if (in_array($this->tool, ['request', 'import'], true)) {
            $workflow->authorizeSubmission($actor);
        }

        return match ($this->tool) {
            'request' => app(PaymentPlanController::class)->creationData(request()) + [
                'paymentFormAction' => route('payment.erp.panel.submit'),
                'paymentFormBack' => $back,
            ],
            'documents' => app(Controller::class)->requestAttachmentData(request(), $this->paymentId) + [
                'attachmentRoute' => 'payment.erp.panel.documents.',
                'paymentFormBack' => $back,
            ],
            'archive' => app(HistoryArchive::class)->viewData(request(), $workflow) + [
                'archiveUrl' => self::getUrl(['tool' => 'archive'], panel: 'erp'),
            ],
            'import' => [],
        };
    }
}
