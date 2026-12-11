<?php

namespace Tests\Feature;

use App\Models\MasterDivisi;
use App\Models\PaymentCategory;
use App\Models\PaymentPlan;
use App\Models\User;
use App\Modules\PaymentPlan\Native\RequestMutationController;
use App\Modules\PaymentPlan\Native\Workflow;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PaymentPlanRequestMutationTest extends TestCase
{
    use RefreshDatabase;

    public function test_row_actions_edit_and_delete_an_unprocessed_request(): void
    {
        [$payment, $input, $company] = $this->submitRequest();
        $id = $payment->id_payment;
        $edit = route('payment.erp.requests.edit', $id);
        $update = route('payment.erp.requests.update', $id);
        $delete = route('payment.erp.requests.destroy', $id);
        $item = $payment->details()->sole();
        $this->get(route('payment.index'))->assertOk()->assertSee($edit)->assertSee($delete);
        $this->get($edit)->assertOk()->assertSee('Original request')->assertSee('Original item');

        $revision = RequestMutationController::revision($payment, $this->stage($id));
        $input['revision'] = $revision;
        $input['request_initial_approval'] = '1';
        $input['vendor_toko'] = 'Vendor updated';
        $input['items'] = [
            ['id' => $item->id_detail, 'keterangan' => 'Edited item', 'qty' => '2', 'harga_satuan' => '150.05'],
            ['nama_item' => 'New item', 'keterangan' => 'Manual amount', 'qty' => '1', 'nominal' => '10'],
        ];
        $this->put($update, $input)->assertRedirect(route('payment.index'))->assertSessionHasNoErrors();

        $saved = $payment->fresh();
        $this->assertSame($payment->no_transaksi, $saved->no_transaksi);
        $this->assertSame('VENDOR UPDATED', $saved->vendor_toko);
        $this->assertEquals(310.10, $saved->nominal);
        $this->assertCount(2, $saved->details);
        $this->assertDatabaseHas('erp_payment_workflows', [
            'payment_id' => $id, 'request_status' => 'submitted', 'request_approval_required' => true,
        ]);
        Storage::disk('local')->assertExists($item->bukti_file);
        $this->assertSame(app(Workflow::class)->fingerprint($saved), $this->stage($id)->request_fingerprint);
        $this->putJson($update, $input)->assertConflict();
        $this->deleteJson($delete, ['revision' => $revision])->assertConflict();

        $finance = User::factory()->create();
        $finance->companies()->attach($company->id, ['is_default' => true]);
        $role = Role::create(['code' => Workflow::FINANCE, 'name' => 'Finance']);
        $finance->platformRoles()->attach($role->id, ['company_id' => $company->id]);
        $admin = auth()->user();
        $current = RequestMutationController::revision($saved, $this->stage($id));
        $this->actingAs($finance)->get($edit)->assertForbidden();
        $this->deleteJson($delete, ['revision' => $current])->assertForbidden();
        $this->actingAs($admin)->delete($delete, ['revision' => $current])->assertRedirect(route('payment.index'));
        $this->assertModelMissing($payment);
        $this->assertModelMissing($item);
        $this->assertDatabaseMissing('erp_payment_workflows', ['payment_id' => $id]);
        $this->assertDatabaseCount('journal_headers', 0);
        Storage::disk('local')->assertMissing($item->bukti_file);
    }

    public function test_decided_request_has_disabled_actions_and_rejects_direct_mutations(): void
    {
        [$payment, $input] = $this->submitRequest();
        $id = $payment->id_payment;
        DB::table('erp_payment_workflows')->where('payment_id', $id)
            ->update(['request_decided_at' => now(), 'request_status' => 'ready']);
        $edit = route('payment.erp.requests.edit', $id);
        $this->get(route('payment.index'))->assertOk()->assertDontSee($edit)
            ->assertSee(__('payment_request_edit.unavailable'));
        $this->get($edit)->assertConflict();
        $input['revision'] = str_repeat('0', 64);
        $this->putJson(route('payment.erp.requests.update', $id), $input)->assertConflict();
        $this->deleteJson(route('payment.erp.requests.destroy', $id), ['revision' => $input['revision']])->assertConflict();
        $this->assertModelExists($payment);
    }

    private function submitRequest(): array
    {
        config(['payment_plan_erp.enabled' => true, 'platform.legacy_sync_enabled' => false, 'customs.enabled' => false]);
        Storage::fake('local');
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('DATE_FORMAT', fn ($date, $format) => substr($date, 0, 7), 2);
        }
        $company = Company::create(['code' => 'MGI', 'name' => 'MGI']);
        $admin = User::factory()->create(['role' => 'ADMIN']);
        $admin->companies()->attach($company->id, ['is_default' => true]);
        $division = MasterDivisi::create(['kode_divisi' => 'UJI', 'nama_divisi' => 'Divisi Uji']);
        $category = PaymentCategory::create(['name' => 'KATEGORI UJI', 'slug' => 'request-mutation-test', 'is_active' => true]);
        $input = [
            'id_divisi' => $division->id_divisi, 'tgl_pengajuan' => '2026-12-11',
            'kategori_payment' => $category->name, 'vendor_toko' => 'Vendor', 'penerima_pj' => 'Recipient',
            'keterangan' => 'Original request', 'items' => [['keterangan' => 'Original item', 'qty' => '1', 'harga_satuan' => '100']],
        ];
        $creation = $input;
        $creation['items'][0]['bukti_file'] = UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\n%%EOF");
        $this->actingAs($admin)->post(route('payment.store'), $creation)
            ->assertRedirect(route('payment.index'))->assertSessionHasNoErrors();

        return [PaymentPlan::query()->sole(), $input, $company];
    }

    private function stage(int $id): object
    {
        return DB::table('erp_payment_workflows')->where('payment_id', $id)->firstOrFail();
    }
}
