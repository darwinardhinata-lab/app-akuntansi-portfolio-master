<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentPlanVendorMasterTest extends TestCase
{
    use RefreshDatabase;

    public function test_master_sets_balance_and_manual_payment_suggests_suppliers(): void
    {
        config(['payment_plan_erp.enabled' => false]);
        $this->actingAs(User::factory()->create(['role' => 'ADMIN']));

        $this->get(route('helper.create'))->assertOk()
            ->assertSeeText('Tambah Vendor/Customer')
            ->assertSeeText('Kredit (Utang)')
            ->assertSeeText('Debet (Piutang)');
        foreach ([
            ['vendor', 'vendor-test', 'Pemasok Uji', 'KREDIT'],
            ['customer', 'customer-test', 'Pelanggan Uji', 'DEBET'],
        ] as [$type, $code, $name, $balance]) {
            $this->post(route('helper.store'), [
                'party_type' => $type, 'helper_code' => $code, 'entity_name' => $name,
                'normal_balance' => $balance === 'DEBET' ? 'KREDIT' : 'DEBET',
            ])->assertRedirect(route('helper.index'))->assertSessionHasNoErrors();
            $this->assertDatabaseHas('helper_codes', [
                'helper_code' => strtoupper($code), 'entity_name' => $name, 'normal_balance' => $balance,
            ]);
        }

        $this->get(route('helper.index'))->assertOk()->assertSeeText('Master Vendor/Customer');
        $this->get(route('payment.create'))->assertOk()
            ->assertSee('id="payment-vendor-text" name="vendor_toko"', false)
            ->assertSee('payment-plan/vendor-entry.js')->assertSee('value="Pemasok Uji"', false)
            ->assertDontSee('value="Pelanggan Uji"', false);

        $this->getJson(route('payment.api.vendors', ['q' => 'VENDOR-TEST']))->assertExactJson([
            ['id' => 'Pemasok Uji', 'text' => 'Pemasok Uji'],
        ]);
    }
}
