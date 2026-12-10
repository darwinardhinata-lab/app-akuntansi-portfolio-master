<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\PaymentPlan\Native\Workflow;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentPlanHistoryArchiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_archive_is_searchable_read_only_and_limited_to_authorized_company_roles(): void
    {
        config([
            'payment_plan_erp.enabled' => true,
            'platform.legacy_sync_enabled' => false,
            'customs.enabled' => false,
            'payment_plan_archive.snapshot' => base64_encode(gzencode(json_encode([
                ['ARCH-001', '2026-05-01', '111103', '10.000', false, false, false, 'journal_credit', 1],
                ['ARCH-002', null, '112201', 'Rp 2.000', true, true, true, 'pending', 2],
            ], JSON_THROW_ON_ERROR))),
        ]);
        $company = Company::create(['code' => 'MGI', 'name' => 'MGI']);
        $admin = User::factory()->create(['role' => 'ADMIN']);
        $admin->companies()->attach($company->id, ['is_default' => true]);

        $this->get(route('payment.archive'))->assertRedirect(route('login'));
        $this->actingAs($admin)->get(route('payment.archive'))
            ->assertOk()->assertSee('ARCH-001')->assertSee('ARCH-002')->assertSee('Mata uang belum terverifikasi');
        $this->get(route('payment.archive', ['search' => 'arch-002']))
            ->assertOk()->assertSee('ARCH-002')->assertDontSee('ARCH-001');
        $this->get(route('payment.archive', ['search' => '111103', 'to' => '2026-05-01']))
            ->assertOk()->assertSee('ARCH-001')->assertDontSee('ARCH-002');
        $this->post(route('payment.archive'))->assertMethodNotAllowed();
        $this->assertDatabaseCount('transaksi_payment_plan', 0);
        $this->assertDatabaseCount('erp_payment_workflows', 0);
        $this->assertDatabaseCount('journal_headers', 0);

        $manager = User::factory()->create(['role' => 'STAFF']);
        $manager->companies()->attach($company->id, ['is_default' => true]);
        $role = Role::create(['code' => Workflow::MANAGER, 'name' => 'Division Manager']);
        $manager->platformRoles()->attach($role->id, ['company_id' => $company->id]);
        $this->actingAs($manager)->get(route('payment.archive'))->assertNotFound();

        config(['payment_plan_archive.snapshot' => null]);
        $this->actingAs($admin)->get(route('payment.archive'))->assertNotFound();
    }
}
