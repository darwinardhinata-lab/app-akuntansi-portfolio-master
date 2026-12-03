<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\Permission;
use App\Modules\Platform\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class PaymentPlanPrimaryNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_primary_menu_uses_company_scoped_payment_roles_without_panel(): void
    {
        config(['platform.filament_enabled' => false, 'platform.legacy_sync_enabled' => false, 'customs.enabled' => false, 'payment_plan_v33.enabled' => true,
            'payment_plan_v33.bank_workflow' => true, 'payment_plan_v33.primary_navigation' => true]);
        $company = Company::create(['code' => 'MGI', 'name' => 'MGI', 'base_currency' => 'IDR', 'active' => true]);
        $requester = Role::create(['code' => 'PPL_REQUESTER', 'name' => 'Requester']);
        $panel = Role::create(['code' => 'DEMO_PANEL', 'name' => 'Panel']);
        $panel->permissions()->attach(Permission::create(['code' => 'erp.panel.access', 'resource' => 'erp.panel', 'action' => 'access'])->id);
        $authorized = User::factory()->create();
        $denied = User::factory()->create();
        $roleOnly = User::factory()->create();
        foreach ([$authorized, $denied, $roleOnly] as $user) {
            $user->companies()->attach($company->id, ['is_default' => true]);
        }
        $authorized->platformRoles()->attach([$requester->id, $panel->id], ['company_id' => $company->id]);
        $denied->platformRoles()->attach($panel->id, ['company_id' => $company->id]);
        $roleOnly->platformRoles()->attach($requester->id, ['company_id' => $company->id]);

        $workspace = route('payment.index');
        $this->get($workspace)->assertRedirect(route('login'));
        foreach ([$authorized, $roleOnly] as $user) {
            $this->actingAs($user)->get(route('dashboard.index'))->assertOk()->assertSee('href="'.$workspace.'"', false);
            $this->get(route('payment-plan-v33.workspace'))->assertRedirect($workspace);
            $this->get($workspace)->assertOk()->assertSee('bankInboxPanel')->assertSee(route('payment.legacy'))
                ->assertDontSee('/erp-panel/bank-payments');
        }

        $this->actingAs($denied)->get($workspace)->assertForbidden();
        $this->get(route('payment-plan-v33.data'))->assertForbidden();

        config(['platform.filament_enabled' => true]);
        $this->actingAs($authorized)->get('/erp-panel/bank-payments')->assertRedirect($workspace);
        $this->actingAs($denied)->get('/erp-panel/bank-payments')->assertForbidden();

        config(['payment_plan_v33.primary_navigation' => false]);
        // Both legacy entry points still dispatch to the existing controller with the flag off.
        $legacy = \Mockery::mock(\App\Http\Controllers\PaymentPlanController::class)->makePartial();
        $legacy->shouldReceive('legacyIndex')->twice()->with(\Mockery::type(Request::class))->andReturn('legacy screen');
        $this->app->instance(\App\Http\Controllers\PaymentPlanController::class, $legacy);
        foreach (['payment.index', 'payment.legacy'] as $name) {
            \Illuminate\Support\Facades\Route::getRoutes()->getByName($name)->flushController();
            $this->get(route($name))->assertOk()->assertSee('legacy screen');
        }
    }
}