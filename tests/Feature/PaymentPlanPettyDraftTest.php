<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentPlanPettyDraftTest extends TestCase
{
    use RefreshDatabase;

    public function test_petty_draft_and_acknowledgements_do_not_move_money(): void
    {
        config(['payment_plan_v33.enabled' => true, 'payment_plan_v33.bank_workflow' => true,
            'payment_plan_v33.petty_drafts' => false, 'platform.legacy_sync_enabled' => false, 'customs.enabled' => false]);
        $company = Company::create(['code' => 'MGI', 'name' => 'Synthetic', 'active' => true, 'base_currency' => 'IDR']);
        $roles = [];
        foreach (['REQUESTER', 'DIVISION_MANAGER', 'GENERAL_MANAGER'] as $code) {
            $roles[$code] = Role::create(['code' => 'PPL_'.$code, 'name' => $code]);
        }
        $user = function (string ...$codes) use ($company, $roles) {
            $actor = User::factory()->create();
            $actor->companies()->attach($company->id, ['is_default' => true]);
            foreach ($codes as $code) $actor->platformRoles()->attach($roles[$code]->id, ['company_id' => $company->id]);
            return $actor;
        };
        $owner = $user('REQUESTER');
        $manager = $user('DIVISION_MANAGER', 'GENERAL_MANAGER');
        $gm = $user('GENERAL_MANAGER');
        $other = $user('DIVISION_MANAGER');
        $dept = DB::table('master_divisi')->insertGetId(['kode_divisi' => 'PCT', 'nama_divisi' => 'Synthetic', 'status_aktif' => 1]);
        foreach ([$owner, $manager] as $member) $member->forceFill(['id_divisi' => $dept])->save();
        DB::table('ppl_financial_contexts')->insert(['company_id' => $company->id, 'settings' => '{}']);
        $journals = DB::table('journal_headers')->count();
        $labels = ['Kas uji', 'Synthetic cash', '测试现金'];
        $id = (string) Str::uuid();
        $draft = ['id' => $id, 'kind' => 'petty', 'payee' => 'Synthetic', 'subject' => $labels, 'purpose' => $labels,
            'amount' => '20.50', 'due' => '2026-12-04', 'lines' => [['description' => $labels, 'qty' => '2', 'unitPrice' => '10.25']]];
        $this->actingAs($owner)->postJson(route('payment-plan-v33.request'), $draft)->assertNotFound();
        config(['payment_plan_v33.petty_drafts' => true]);
        $this->postJson(route('payment-plan-v33.request'), array_replace($draft, ['amount' => '20.51']))
            ->assertUnprocessable()->assertJsonPath('error', 'line_total_mismatch');
        $this->postJson(route('payment-plan-v33.request'), $draft)->assertCreated()
            ->assertJsonPath('request.route', 'petty')->assertJsonPath('request.currency', 'IDR');
        $action = fn ($actor, $name, $version) => $this->actingAs($actor)->postJson(route('payment-plan-v33.action'), [
            'id' => $id, 'action' => $name, 'version' => $version, 'mutationId' => (string) Str::uuid(), 'input' => [],
        ]);
        $action($owner, 'submit', 1)->assertOk()->assertJsonPath('request.status', 'petty_review');
        $action($owner, 'ack_manager', 2)->assertForbidden();
        $action($other, 'ack_manager', 2)->assertForbidden();
        $action($manager, 'ack_manager', 2)->assertOk()->assertJsonPath('version', 3);
        $action($manager, 'ack_gm', 3)->assertForbidden()->assertJsonPath('error', 'role_separation');
        $action($gm, 'ack_gm', 3)->assertOk()->assertJsonPath('version', 4);
        $action($gm, 'confirm_paid', 4)->assertConflict();
        $this->assertDatabaseHas('ppl_events', ['request_id' => $id, 'event' => 'ack_gm', 'actor_user_id' => $gm->id]);
        $topup = array_replace($draft, ['id' => (string) Str::uuid(), 'kind' => 'petty_topup', 'recipientBank' => 'TEST', 'recipientAccount' => 'TEST']);
        $this->actingAs($owner)->postJson(route('payment-plan-v33.request'), $topup)->assertCreated()
            ->assertJsonPath('request.category', 'petty_topup');
        $this->postJson(route('payment-plan-v33.action'), ['id' => $topup['id'], 'action' => 'submit', 'version' => 1,
            'mutationId' => 'topup-blocked', 'input' => []])->assertConflict()->assertJsonPath('error', 'cash_adapter_required');
        $this->assertDatabaseCount('journal_headers', $journals);
        $this->assertDatabaseCount('ppl_payment_events', 0);
        $this->assertDatabaseCount('ppl_reservations', 0);
    }
}