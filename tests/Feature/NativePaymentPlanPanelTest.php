<?php

namespace Tests\Feature;

use App\Filament\Pages\NativePaymentBatches;
use App\Filament\Pages\NativePaymentPlans;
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
use Illuminate\Support\Facades\DB;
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

    public function test_batch_can_be_prepared_and_reviewed_by_distinct_roles_in_filament(): void
    {
        [$finance, $payment, $pending, , $company] = $this->fixture(Workflow::FINANCE);
        $category = PaymentCategory::where('name', 'PEMBELIAN & OPERASIONAL')->sole();
        config(['payment_plan_erp.accounting_enabled' => true, 'payment_plan_erp.direct_expense_category_ids' => [$category->id]]);
        DB::table('erp_payment_workflows')->where('payment_id', $payment->id_payment)
            ->update(['planned_funding_account' => '111103', 'planned_expense_coa' => '620001']);
        $this->actingAs($finance)->get('/erp-panel/payment-batches')->assertOk()->assertSee('Siapkan Batch');
        $this->prepareLivewire();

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

        $permission = Permission::where('code', 'erp.panel.access')->value('id');
        $roleUser = function (string $code) use ($company, $permission): User {
            $role = Role::create(['code' => $code, 'name' => $code]);
            $role->permissions()->attach($permission);
            $user = User::factory()->create(['role' => 'STAFF']);
            $user->companies()->attach($company->id, ['is_default' => true]);
            $user->platformRoles()->attach($role->id, ['company_id' => $company->id]);

            return $user;
        };
        $director = $roleUser(Workflow::DIRECTOR);
        $gm = $roleUser(Workflow::GM);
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
