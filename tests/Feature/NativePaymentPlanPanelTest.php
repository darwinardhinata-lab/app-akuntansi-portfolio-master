<?php

namespace Tests\Feature;

use App\Filament\Pages\NativePaymentBatches;
use App\Filament\Pages\NativePaymentHistory;
use App\Filament\Pages\NativePaymentPlans;
use App\Filament\Pages\NativePaymentTools;
use App\Filament\Pages\NativePaymentSettlement;
use App\Models\ErpPaymentBatch;
use App\Models\PaymentCategory;
use App\Models\MasterDivisi;
use App\Models\PaymentPlan;
use App\Models\User;
use App\Modules\PaymentPlan\Native\Workflow;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\Permission;
use App\Modules\Platform\Models\Role;
use Database\Seeders\PlatformPermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class NativePaymentPlanPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_can_filter_and_plan_accounts_without_posting(): void
    {
        [$finance, $active, $other, $role] = $this->fixture(Workflow::FINANCE);
        $this->actingAs($finance)->get('/erp-panel/payment-plans')->assertOk()->assertSee($active->no_transaksi);
        $this->prepareLivewire();

        $action = TestAction::make('planAccounts')->table($active);
        $test = Livewire::test(NativePaymentPlans::class)->assertOk()
            ->assertCanSeeTableRecords([$active, $other])
            ->searchTable('ALFA')
            ->assertCanSeeTableRecords([$active])
            ->assertCanNotSeeTableRecords([$other])
            ->searchTable('')
            ->filterTable('workflow_stage', 'ready')
            ->assertCanSeeTableRecords([$active])
            ->assertCanNotSeeTableRecords([$other])
            ->assertActionVisible($action)
            ->mountAction($action)
            ->setActionData(['funding_account' => '111103', 'expense_coa' => '620001'])
            ->callMountedAction()
            ->assertHasNoErrors();

        $this->assertDatabaseHas('erp_payment_workflows', [
            'payment_id' => $active->id_payment,
            'planned_funding_account' => '111103', 'planned_expense_coa' => '620001',
            'batch_id' => null,
        ]);
        $this->assertDatabaseCount('journal_headers', 0);
        $this->assertDatabaseCount('erp_payment_confirmations', 0);

        $role->permissions()->detach();
        $test->call('$refresh')->assertForbidden();
    }

    public function test_division_manager_only_sees_own_division_and_cannot_plan_accounts(): void
    {
        [$manager, $active, $other] = $this->fixture(Workflow::MANAGER);
        $this->actingAs($manager)->get('/erp-panel/payment-plans')->assertOk()
            ->assertSee($active->no_transaksi)->assertDontSee($other->no_transaksi);
        $this->prepareLivewire();
        Livewire::test(NativePaymentPlans::class)->assertOk()->assertCanSeeTableRecords([$active])
            ->assertCanNotSeeTableRecords([$other])
            ->assertActionHidden(TestAction::make('planAccounts')->table($active));
    }

    public function test_request_through_journal_agrees_across_filament_and_operational_views(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-14 13:00:00', 'Asia/Jakarta'));
        Storage::fake('local');

        [$finance, $template, $pending, , $company] = $this->fixture(Workflow::FINANCE);
        DB::connection()->getPdo()->sqliteCreateFunction('DATE_FORMAT', fn ($date, $format) => substr($date, 0, 7), 2);
        config(['platform.period_lock_enabled' => true, 'platform.posting_intents_enabled' => true,
            'payment_plan_v33.posting' => false]);
        $category = PaymentCategory::where('name', 'PEMBELIAN & OPERASIONAL')->sole();
        config(['payment_plan_erp.accounting_enabled' => true, 'payment_plan_erp.direct_expense_category_ids' => [$category->id]]);
        $permission = Permission::where('code', 'erp.panel.access')->value('id');
        $roleUser = function (string $code, ?int $division = null) use ($company, $permission): User {
            $role = Role::create(['code' => $code, 'name' => $code]);
            $role->permissions()->attach($permission);
            $user = User::factory()->create(['role' => 'STAFF', 'id_divisi' => $division]);
            $user->companies()->attach($company->id, ['is_default' => true]);
            $user->platformRoles()->attach($role->id, ['company_id' => $company->id]);

            return $user;
        };
        $director = $roleUser(Workflow::DIRECTOR);
        $gm = $roleUser(Workflow::GM);

        $manager = $roleUser(Workflow::MANAGER, $template->id_divisi);
        $list = NativePaymentPlans::getUrl(panel: 'erp');
        $request = [
            'id_divisi' => $template->id_divisi, 'tgl_pengajuan' => '2026-12-14',
            'kategori_payment' => $category->name, 'vendor_toko' => 'Vendor alur lengkap',
            'penerima_pj' => 'Pemohon uji', 'rekening_va' => '123456',
            'request_initial_approval' => '1',
            'items' => [
                ['keterangan' => 'Item A', 'nominal' => '100.10'],
                ['keterangan' => 'Item B', 'nominal' => '150.15'],
            ],
        ];
        $this->actingAs($finance)->post(route('payment.erp.panel.submit'), $request)->assertForbidden();
        $this->actingAs($manager)->post(route('payment.erp.panel.submit'), array_replace($request, [
            'id_divisi' => $pending->id_divisi,
        ]))->assertForbidden();
        $this->post(route('payment.erp.panel.submit'), $request)->assertRedirect($list)->assertSessionHasNoErrors();
        $payment = PaymentPlan::where('vendor_toko', 'VENDOR ALUR LENGKAP')->sole();
        $this->assertDatabaseHas('erp_payment_workflows', [
            'payment_id' => $payment->id_payment, 'requester_id' => $manager->id, 'request_status' => 'submitted',
        ]);
        $legacy = route('payment.index', ['search' => $payment->no_transaksi]);
        $this->get($legacy)->assertOk()->assertSee($payment->no_transaksi)->assertSee('250,25')
            ->assertSee(__('payment_plan_panel.submitted'))->assertDontSee($pending->no_transaksi);
        $this->get($list)->assertOk()->assertSee($payment->no_transaksi)->assertSee('250,25')
            ->assertSee(__('payment_plan_panel.submitted'))->assertDontSee($pending->no_transaksi);
        $this->prepareLivewire();
        $decide = TestAction::make('requestDecision')->table($payment);
        Livewire::test(NativePaymentPlans::class)->assertActionHidden($decide);
        $this->actingAs($director);
        Livewire::test(NativePaymentPlans::class)
            ->mountAction($decide)->setActionData(['decision' => 'reject'])->callMountedAction()->assertHasErrors();
        Livewire::test(NativePaymentPlans::class)
            ->callAction($decide, ['decision' => 'approve'])->assertHasNoErrors()->assertActionHidden($decide);
        $this->assertDatabaseHas('erp_payment_workflows', [
            'payment_id' => $payment->id_payment, 'request_status' => 'ready', 'request_director_id' => $director->id,
        ]);

        $this->actingAs($finance)->get($legacy)->assertOk()->assertSee(__('payment_plan_panel.ready'));
        Livewire::test(NativePaymentPlans::class)->callAction(TestAction::make('planAccounts')->table($payment), [
            'funding_account' => '111103', 'expense_coa' => '620001',
            'revision' => Workflow::accountPlanRevision(DB::table('erp_payment_workflows')->where('payment_id', $payment->id_payment)->sole()),
        ])->assertHasNoErrors();
        $this->get('/erp-panel/payment-batches')->assertOk()->assertSee('Siapkan Batch');

        $test = Livewire::test(NativePaymentBatches::class)->assertOk()->mountAction('createBatch');
        $payload = [
            'business_date' => '2026-12-14', 'funding_account' => '111103',
            'lines' => [['payment_id' => (string) $payment->id_payment, 'recipient_bank' => 'Mandiri',
                'expense_coa' => '620001', 'direct_operating_expense' => false]],
        ];
        $test->setActionData($payload)->callMountedAction()->assertOk();
        $this->assertDatabaseCount('erp_payment_batches', 0);
        $payload['lines'][0]['direct_operating_expense'] = true;
        $test->setActionData($payload)->callMountedAction()->assertOk()->assertHasNoErrors();

        $batch = ErpPaymentBatch::query()->sole();
        $this->assertEquals($finance->id, $batch->maker_id);
        $this->assertDatabaseHas('erp_payment_workflows', ['payment_id' => $payment->id_payment, 'batch_id' => $batch->id]);
        $this->assertDatabaseHas('erp_payment_workflows', ['payment_id' => $pending->id_payment, 'batch_id' => null]);

        $approve = TestAction::make('approve')->table($batch);
        $authorize = TestAction::make('authorize')->table($batch);
        Livewire::test(NativePaymentBatches::class)->assertActionHidden($approve)->assertActionHidden($authorize);
        $this->actingAs($gm);
        Livewire::test(NativePaymentBatches::class)->assertActionHidden($authorize);
        $this->actingAs($director);
        Livewire::test(NativePaymentBatches::class)->assertActionHidden('createBatch')
            ->mountAction($approve)->assertSet('mountedActions.0.name', 'approve')
            ->callMountedAction()->assertHasNoErrors()->assertActionHidden($approve);
        $this->actingAs($gm);
        Livewire::test(NativePaymentBatches::class)->callAction($authorize)->assertHasNoErrors();
        $this->assertDatabaseHas('erp_payment_batches', ['id' => $batch->id, 'director_id' => $director->id, 'authorizer_id' => $gm->id]);
        $this->assertDatabaseCount('erp_payment_confirmations', 0);
        $this->assertDatabaseCount('journal_headers', 0);

        $settlement = NativePaymentSettlement::getUrl(['batch' => $batch->id], panel: 'erp');
        $preview = NativePaymentSettlement::getUrl(['batch' => $batch->id, 'preview' => $payment->id_payment], panel: 'erp');
        $args = ['batch' => $batch->id, 'payment' => $payment->id_payment];
        $confirm = route('payment.erp.panel.confirm', $args);
        $post = route('payment.erp.panel.post', $args);
        $proof = route('payment.erp.panel.proof', $args);
        $input = fn (array $overrides = []): array => array_replace([
            'version' => '0', 'bank_reference' => 'TEST-SETTLE-1', 'amount' => '250.25',
            'paid_date' => '2026-12-14',
            'proof' => UploadedFile::fake()->createWithContent('test-proof.pdf', "%PDF-1.4\n%%EOF"),
        ], $overrides);

        $this->post($confirm, $input())->assertForbidden();
        $this->actingAs($finance)->get($settlement)->assertOk()->assertSee($confirm)
            ->assertSee(__('payment_settlement_panel.proof'));
        $this->postJson($confirm, $input(['proof' => UploadedFile::fake()->createWithContent('wrong.txt', 'invalid')]))
            ->assertUnprocessable()->assertJsonValidationErrors('proof');
        $this->post($confirm, $input(['amount' => '250.24']))->assertConflict();
        $this->assertDatabaseCount('erp_payment_confirmations', 0);
        $this->post($confirm, $input())->assertRedirect($settlement);
        $this->post(route('payment.erp.confirm', $args), $input())->assertRedirect(route('payment.erp.batch', $batch));
        $this->assertDatabaseCount('erp_payment_confirmations', 1);
        $this->get($legacy)->assertOk()->assertSee(__('payment_plan_panel.paid'))->assertSee('250,25');
        $this->get($list)->assertOk()->assertSee(__('payment_plan_panel.paid'))->assertSee('250,25');
        $this->assertDatabaseHas('transaksi_payment_plan', ['id_payment' => $payment->id_payment, 'status_payment' => 'PAID']);
        $this->assertDatabaseCount('journal_headers', 0);
        $this->get($proof)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($preview)->assertForbidden();

        $accountant = $roleUser(Workflow::ACCOUNTANT);
        $page = $this->actingAs($accountant)->get($preview)->assertOk()
            ->assertSee($post)->assertSee('620001')->assertSee('111103')->assertSee('250,25');
        $oldPreview = $this->get(route('payment.erp.posting.preview', $args))->assertOk()
            ->assertSee('620001')->assertSee('111103')->assertSee('250,25');
        $this->assertSame($payment->no_transaksi, $oldPreview->viewData('snapshot')['doc']);
        $this->assertDatabaseCount('journal_headers', 0);
        preg_match('/name="token" value="([a-f0-9]{64})"/', $page->getContent(), $matches);
        $this->assertNotEmpty($matches[1] ?? null);
        $intent = ['version' => '1', 'token' => $matches[1]];
        $this->assertSame($intent['token'], $oldPreview->viewData('token'));
        DB::table('accounting_periods')->insert(['month' => '2026-12', 'closed' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->post($post, $intent)->assertConflict();
        $this->assertDatabaseCount('journal_headers', 0);
        DB::table('accounting_periods')->where('month', '2026-12')->update(['closed' => false]);
        $this->post($post, $intent)->assertRedirect($settlement);
        $this->post(route('payment.erp.posting.store', $args), $intent)->assertRedirect(route('payment.erp.batch', $batch));
        $this->post($post, $intent)->assertRedirect($settlement);
        $this->assertDatabaseCount('journal_headers', 1);
        $this->assertDatabaseCount('journal_details', 2);
        $journal = DB::table('journal_headers')->sole();
        $this->assertDatabaseHas('journal_headers', [
            'journal_id' => $journal->journal_id, 'payment_id' => $payment->id_payment,
            'source_doc_no' => $payment->no_transaksi, 'debit' => '250.25', 'credit' => '250.25',
        ]);
        $this->assertDatabaseHas('journal_details', ['account_code' => '620001', 'position' => 'DEBET', 'amount' => '250.25']);
        $this->assertDatabaseHas('journal_details', ['account_code' => '111103', 'position' => 'KREDIT', 'amount' => '250.25']);
        $this->get($legacy)->assertOk()->assertSee(__('payment_plan_panel.posted'))->assertSee('250,25');
        $this->get($list)->assertOk()->assertSee(__('payment_plan_panel.posted'))->assertSee('250,25');
        $this->get(route('payment.erp.batch', $batch))->assertOk()->assertSee($journal->journal_id);
        $this->assertDatabaseHas('transaksi_payment_plan', ['id_payment' => $payment->id_payment, 'status_payment' => 'POSTED']);
        $this->get($settlement)->assertOk()->assertDontSee($post)->assertSee($journal->journal_id);
        $printSettlement = route('payment.erp.print', [$payment->id_payment, 'settlement']);
        $this->get(NativePaymentPlans::getUrl(panel: 'erp'))->assertOk()->assertSee($printSettlement);
        $this->get($printSettlement)->assertOk()->assertSee('250')->assertSee('结算');
    }

    public function test_manager_can_create_import_and_manage_private_documents_from_the_panel(): void
    {
        Storage::fake('local');
        [$manager, $own, $outside, $role] = $this->fixture(Workflow::MANAGER);
        $list = NativePaymentPlans::getUrl(panel: 'erp');
        $tool = fn (string $name, array $query = []) => NativePaymentTools::getUrl(['tool' => $name] + $query, panel: 'erp');
        $submit = route('payment.erp.panel.submit');
        $pdf = fn (string $name) => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n".$name."\n%%EOF");
        $this->actingAs($manager)->get($list)->assertOk()->assertSee($tool('request'))->assertSee($tool('import'));
        $this->get($tool('request'))->assertOk()->assertSee($submit)->assertSee('request_attachments[]')->assertSee('Divisi A')->assertDontSee('Divisi B');
        $this->get($tool('documents', ['payment' => $outside->id_payment]))->assertNotFound();
        $this->get($tool('documents', ['payment' => $own->id_payment]))->assertOk()
            ->assertDontSee(route('payment.erp.panel.documents.add', $own->id_payment));
        $this->get($tool('archive'))->assertNotFound();

        $this->post($submit, [
            'id_divisi' => $own->id_divisi, 'tgl_pengajuan' => '2026-12-14',
            'kategori_payment' => $own->kategori_payment, 'vendor_toko' => 'VENDOR FORM UJI',
            'penerima_pj' => 'Pemohon Uji', 'items' => [['keterangan' => 'Jasa', 'nominal' => '10.25']],
            'request_attachments' => [$pdf('invoice-awal.pdf')],
        ])->assertSessionHasNoErrors()->assertRedirect($list);
        $payment = PaymentPlan::where('vendor_toko', 'VENDOR FORM UJI')->sole()->id_payment;
        $documents = $tool('documents', ['payment' => $payment]);
        $initial = DB::table('erp_payment_request_attachments')->where('payment_id', $payment)->sole();

        $this->get($list)->assertOk()->assertSee(route('payment.erp.print', [$payment, 'request']));
        $this->get($documents)->assertOk()->assertSee('invoice-awal.pdf');
        $this->post(route('payment.erp.panel.documents.add', $payment), ['attachment' => $pdf('nota.pdf')])
            ->assertRedirect($documents);
        $this->get(route('payment.erp.request-attachments.preview', [$payment, $initial->id]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->patch(route('payment.erp.panel.documents.replace', [$payment, $initial->id]), ['attachment' => $pdf('invoice-revisi.pdf')])
            ->assertRedirect($documents);
        Storage::disk('local')->assertMissing($initial->path);
        $note = DB::table('erp_payment_request_attachments')->where('name', 'nota.pdf')->sole();
        $this->delete(route('payment.erp.panel.documents.delete', [$payment, $note->id]))->assertRedirect($documents);
        $this->get(route('payment.erp.print', [$payment, 'request']))->assertOk()->assertSee('invoice-revisi.pdf')->assertDontSee('nota.pdf');

        $import = route('payment.erp.panel.import');
        $this->get($tool('import'))->assertOk()->assertSee($import)->assertSee(route('payment.erp.template'));
        $contents = "id_divisi;tgl_pengajuan;kategori_payment;vendor_toko;penerima_pj;rekening_va;nominal;keterangan\n"
            .$own->id_divisi.';2026-12-14;'.$own->kategori_payment.";VENDOR CSV UJI;Pemohon;1;120.25;Impor uji\n";
        $this->post($import, ['file_csv' => UploadedFile::fake()->createWithContent('pengajuan.csv', $contents)])
            ->assertSessionHasNoErrors()->assertRedirect($list);
        $this->assertDatabaseHas('transaksi_payment_plan', ['vendor_toko' => 'VENDOR CSV UJI', 'status_payment' => 'PENGAJUAN']);
        $this->assertDatabaseCount('erp_payment_confirmations', 0);
        $this->assertDatabaseCount('journal_headers', 0);

        $role->permissions()->detach();
        $this->get($tool('request'))->assertForbidden();
        $this->post($submit)->assertForbidden();
        $this->delete(route('payment.erp.panel.documents.delete', [$payment, $initial->id]))->assertForbidden();
    }

    public function test_panel_history_and_filtered_export_use_existing_read_scopes(): void
    {
        [$finance, $ready, $pending] = $this->fixture(Workflow::FINANCE);
        $legacy = $ready->replicate()->fill(['no_transaksi' => 'RIWAYAT-LAMA-UJI']);
        $legacy->save();
        config(['payment_plan_archive.snapshot' => base64_encode(gzencode(json_encode([
            ['ARCH-UJI-A', '2026-05-01', '111103', '10.000', true, false, false, 'journal_credit', 1],
            ['ARCH-UJI-B', null, '112201', '2.000', true, true, true, 'pending', 2],
        ], JSON_THROW_ON_ERROR)))]);
        $category = PaymentCategory::where('name', $ready->kategori_payment)->sole();
        $flow = $category->cash_bank_flow === 'KAS_BANK' ? 'kas-bank' : 'worklist';

        $this->actingAs($finance)->get(NativePaymentHistory::getUrl(panel: 'erp'))
            ->assertOk()->assertSee('RIWAYAT-LAMA-UJI')->assertDontSee($ready->no_transaksi);
        $this->get(NativePaymentTools::getUrl(['tool' => 'archive', 'search' => 'ARCH-UJI-A'], panel: 'erp'))
            ->assertOk()->assertSee('ARCH-UJI-A')->assertDontSee('ARCH-UJI-B');
        $this->get(NativePaymentTools::getUrl(['tool' => 'request'], panel: 'erp'))->assertForbidden();

        $this->prepareLivewire();
        $export = route('payment.erp.export', ['flow' => $flow, 'all' => 1, 'search' => 'Vendor', 'status_payment' => 'ready']);
        $test = Livewire::test(NativePaymentPlans::class)->searchTable('Vendor')->filterTable('workflow_stage', 'ready');
        $action = $test->instance()->getAction($flow === 'kas-bank' ? 'filteredCash' : 'filteredWorklist');
        $this->assertSame($export, $action->getUrl());
        $csv = $this->get($export)->assertOk()->streamedContent();
        $this->assertStringContainsString($ready->no_transaksi, $csv);
        $this->assertStringNotContainsString($pending->no_transaksi, $csv);
        $this->assertStringNotContainsString($legacy->no_transaksi, $csv);
        $this->assertDatabaseCount('journal_headers', 0);
    }

    public function test_desktop_and_mobile_payment_plan_menu_prefer_filament_for_eligible_users(): void
    {
        [$manager, , , $role] = $this->fixture(Workflow::MANAGER);
        DB::connection()->getPdo()->sqliteCreateFunction('DATE_FORMAT', fn ($date, $format) => substr($date, 0, 7), 2);
        $legacy = route('payment.index');
        $panel = NativePaymentPlans::getUrl(panel: 'erp');
        $this->actingAs($manager);

        foreach ([$panel, $legacy] as $destination) {
            $document = new \DOMDocument();
            @$document->loadHTML($this->get($legacy)->assertOk()->getContent());
            $xpath = new \DOMXPath($document);
            foreach (['sidebar', 'bottomNav'] as $nav) {
                $this->assertSame(1, $xpath->query('//*[@id="'.$nav.'"]//a[@href="'.$destination.'"]')->length);
            }
            $role->permissions()->detach();
        }

        $this->get($panel)->assertForbidden();
    }

    private function prepareLivewire(): void
    {
        $this->app->rebinding('request', function ($app, $request): void {
            if (!$request->hasSession()) {
                $request->setLaravelSession($app['session']->driver());
            }
        });
        Filament::setCurrentPanel(Filament::getPanel('erp'));
    }

    private function fixture(string $roleCode): array
    {
        config(['platform.filament_enabled' => true, 'platform.legacy_sync_enabled' => false,
            'payment_plan_erp.enabled' => true, 'customs.enabled' => false]);
        $company = Company::create(['code' => 'MGI', 'name' => 'MGI', 'base_currency' => 'IDR', 'active' => true]);
        $division = MasterDivisi::create(['kode_divisi' => 'DV-A', 'nama_divisi' => 'Divisi A', 'status_aktif' => true]);
        $otherDivision = MasterDivisi::create(['kode_divisi' => 'DV-B', 'nama_divisi' => 'Divisi B', 'status_aktif' => true]);
        $requester = User::factory()->create();
        $user = User::factory()->create(['role' => 'STAFF', 'id_divisi' => $division->id_divisi]);
        $user->companies()->attach($company->id, ['is_default' => true]);
        $this->seed(PlatformPermissionSeeder::class);
        $role = Role::create(['code' => $roleCode, 'name' => $roleCode]);
        $role->permissions()->attach(Permission::where('code', 'erp.panel.access')->value('id'));
        $user->platformRoles()->attach($role->id, ['company_id' => $company->id]);
        DB::table('accounts')->insert([
            ['account_code' => '111103', 'account_name' => 'Mandiri IDR 3', 'coa_type' => 'Cash & Bank',
                'normal_balance' => 'DEBET', 'report_pos' => 'NERACA'],
            ['account_code' => '620001', 'account_name' => 'Beban Jasa', 'coa_type' => 'Beban',
                'normal_balance' => 'DEBET', 'report_pos' => 'LABA RUGI'],
        ]);
        $make = function (string $code, MasterDivisi $unit, bool $approval) use ($company, $requester): PaymentPlan {
            $record = PaymentPlan::create(['no_transaksi' => 'PP-'.$code, 'vendor_toko' => 'Vendor '.$code,
                'id_divisi' => $unit->id_divisi, 'tgl_pengajuan' => '2026-12-14', 'jenis_transaksi' => 'PENDING',
                'kategori_payment' => 'PEMBELIAN & OPERASIONAL', 'penerima_pj' => 'Contoh', 'keterangan' => 'Jasa', 'nominal' => '250.00']);
            app(Workflow::class)->register($record->fresh(), ['id' => $requester->id, 'company' => $company->id,
                'divisions' => [$unit->id_divisi], 'roles' => [Workflow::MANAGER]], $approval);

            return $record;
        };

        return [$user, $make('ALFA', $division, false), $make('BETA', $otherDivision, true), $role, $company];
    }
}
