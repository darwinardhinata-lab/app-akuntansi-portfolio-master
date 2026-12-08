<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentPlanPilotJournalAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_pilot_roles_need_the_accountant_assignment_to_write_journals(): void
    {
        $company = Company::create(['code' => 'MGI', 'name' => 'MGI']);
        $maker = Role::create(['code' => 'PPL_MAKER', 'name' => 'Maker']);
        $accountant = Role::create(['code' => 'PPL_ACCOUNTANT', 'name' => 'Akuntan']);
        $user = User::factory()->create();
        $user->companies()->attach($company->id, ['is_default' => true]);
        $user->platformRoles()->attach($maker->id, ['company_id' => $company->id]);

        $this->actingAs($user);
        $this->get(route('jurnal.index'))->assertOk();
        $this->get(route('jurnal.create'))->assertForbidden();
        $this->postJson(route('jurnal.store'))->assertForbidden();
        $this->postJson(route('jurnal.import'))->assertForbidden();
        $this->putJson(route('jurnal.update', 1))->assertForbidden();
        $this->deleteJson(route('jurnal.destroy', 1))->assertForbidden();
        $this->deleteJson(route('jurnal.massDestroy'))->assertForbidden();

        $user->platformRoles()->attach($accountant->id, ['company_id' => $company->id]);
        $this->get(route('jurnal.create'))->assertOk();
        $this->postJson(route('jurnal.store'))->assertUnprocessable();

        $user->companies()->detach($company->id);
        $this->postJson(route('jurnal.store'))->assertForbidden();
    }

    public function test_existing_users_without_payment_plan_roles_keep_journal_access(): void
    {
        $this->actingAs(User::factory()->create());
        $this->get(route('jurnal.create'))->assertOk();
    }
}
