<?php

namespace Tests\Feature;

use App\Models\MasterDivisi;
use App\Models\PaymentCategory;
use App\Models\PaymentPlan;
use App\Models\User;
use App\Modules\PaymentPlan\Native\Workflow;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ErpPaymentNativeWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_hrga_manager_can_submit_for_hr_and_ga_only(): void
    {
        config(['payment_plan_erp.enabled' => true, 'platform.legacy_sync_enabled' => false, 'customs.enabled' => false]);
        $company = Company::create(['code' => 'MGI', 'name' => 'MGI']);
        $hr = MasterDivisi::create(['kode_divisi' => 'HR', 'nama_divisi' => 'Human Resources']);
        $ga = MasterDivisi::create(['kode_divisi' => 'GA', 'nama_divisi' => 'General Affairs']);
        $warehouse = MasterDivisi::create(['kode_divisi' => 'GDG', 'nama_divisi' => 'Warehouse Testing']);
        $user = User::factory()->create(['email' => 'HRGA-MGI@mgi.erp', 'id_divisi' => $hr->id_divisi]);
        $user->companies()->attach($company->id, ['is_default' => true]);
        $role = Role::create(['code' => Workflow::MANAGER, 'name' => 'Division Manager']);

        $this->actingAs($user)->get(route('payment.create'))->assertForbidden();
        $user->platformRoles()->attach($role->id, ['company_id' => $company->id]);
        $this->get(route('payment.create'))->assertOk()->assertSee('Human Resources')
            ->assertSee('General Affairs')->assertDontSee('Warehouse Testing');
        $category = PaymentCategory::create(['name' => 'UJI DIVISI', 'slug' => 'division-test', 'is_active' => true]);
        $payload = ['tgl_pengajuan' => '2026-12-09', 'kategori_payment' => $category->name,
            'vendor_toko' => 'Contoh', 'penerima_pj' => 'Contoh', 'keterangan' => 'Uji divisi',
            'items' => [['keterangan' => 'Uji', 'qty' => 1, 'harga_satuan' => '20.00']]];
        foreach ([$hr, $ga] as $division) {
            $this->post(route('payment.store'), $payload + ['id_divisi' => $division->id_divisi])
                ->assertRedirect(route('payment.index'))->assertSessionHasNoErrors();
            $this->assertDatabaseHas('transaksi_payment_plan', ['id_divisi' => $division->id_divisi, 'maker_user_id' => $user->id]);
        }
        $this->postJson(route('payment.store'), $payload + ['id_divisi' => $warehouse->id_divisi])->assertForbidden();
        $this->assertDatabaseCount('erp_payment_workflows', 2);
    }

    public function test_erp_form_to_director_finance_batch_and_gm_with_native_prints(): void
    {
        config([
            'payment_plan_erp.enabled' => true, 'payment_plan_v33.enabled' => true,
            'payment_plan_v33.primary_navigation' => true, 'payment_plan_v33.bank_workflow' => true,
            'platform.legacy_sync_enabled' => false, 'customs.enabled' => false,
        ]);
        Storage::fake('local');
        $pdo = DB::connection()->getPdo();
        if (DB::connection()->getDriverName() === 'sqlite') {
            $pdo->sqliteCreateFunction('DATE_FORMAT', fn ($date, $format) => substr($date, 0, 7), 2);
        }
        $company = Company::create(['code' => 'MGI', 'name' => 'MGI']);
        $division = MasterDivisi::create(['kode_divisi' => 'OPS1', 'nama_divisi' => 'Operasional']);
        $otherDivision = MasterDivisi::create(['kode_divisi' => 'OPS2', 'nama_divisi' => 'Teknis']);
        $roles = [];
        foreach ([Workflow::MANAGER, Workflow::DIRECTOR, Workflow::FINANCE, Workflow::GM] as $code) {
            $roles[$code] = Role::create(['code' => $code, 'name' => $code])->id;
        }
        $actor = function (array $codes, ?int $id = null) use ($company, $roles): User {
            $user = User::factory()->create(['id_divisi' => $id]);
            $user->companies()->attach($company->id, ['is_default' => true]);
            foreach ($codes as $code) {
                $user->platformRoles()->attach($roles[$code], ['company_id' => $company->id]);
            }

            return $user;
        };
        $manager = $actor([Workflow::MANAGER], $division->id_divisi);
        $otherManager = $actor([Workflow::MANAGER], $otherDivision->id_divisi);
        $director = $actor([Workflow::DIRECTOR, Workflow::GM]);
        $finance = $actor([Workflow::FINANCE]);
        $gm = $actor([Workflow::GM]);
        $routine = PaymentCategory::create(['name' => 'TAGIHAN RUTIN UJI', 'slug' => 'routine-test', 'is_active' => true]);
        $ordinary = PaymentCategory::create(['name' => 'TAGIHAN NONRUTIN UJI', 'slug' => 'regular-test', 'is_active' => true]);
        config(['payment_plan_erp.request_approval_exempt_categories' => [$routine->id]]);
        DB::table('accounts')->insert([
            'account_code' => '111103', 'account_name' => 'Mandiri IDR 3', 'coa_type' => 'Cash & Bank',
            'normal_balance' => 'DEBET', 'report_pos' => 'NERACA',
        ]);

        DB::table('journal_headers')->insert([
            ['journal_id' => 'BANK-OPEN-TEST', 'transaction_date' => '2026-12-07'],
            ['journal_id' => 'BANK-FUTURE-TEST', 'transaction_date' => '2026-12-09'],
        ]);
        DB::table('journal_details')->insert([
            ['journal_id' => 'BANK-OPEN-TEST', 'account_code' => '111103', 'position' => 'DEBET', 'amount' => '1000.00', 'currency_code' => 'IDR', 'amount_txn' => null],
            ['journal_id' => 'BANK-OPEN-TEST', 'account_code' => '111202', 'position' => 'DEBET', 'amount' => '1800000.00', 'currency_code' => 'USD', 'amount_txn' => '100.00'],
            ['journal_id' => 'BANK-FUTURE-TEST', 'account_code' => '111103', 'position' => 'DEBET', 'amount' => '9999.00', 'currency_code' => 'IDR', 'amount_txn' => null],
        ]);
        $input = [
            'id_divisi' => $division->id_divisi, 'tgl_pengajuan' => '2026-12-08', 'jenis_transaksi' => 'PENDING',
            'kategori_payment' => $ordinary->name, 'vendor_toko' => 'Vendor Example', 'penerima_pj' => 'Recipient Example',
            'rekening_va' => 'ACCOUNT-EXAMPLE', 'keterangan' => 'Contoh tagihan ERP',
            'items' => [['keterangan' => 'Jasa tes', 'qty' => 1, 'harga_satuan' => '100.25',
                'bukti_file' => UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\n%%EOF")]],
        ];
        $this->actingAs($otherManager)->post(route('payment.store'), $input)->assertForbidden();
        $this->actingAs($manager)->get(route('payment.create'))->assertOk()->assertDontSee('Teknis');
        $this->post(route('payment.store'), $input)->assertRedirect(route('payment.index'))->assertSessionHasNoErrors();
        $payment = PaymentPlan::query()->sole();
        $this->assertSame($payment->id_payment, session('erp_payment_print_request'));
        $requestForm = route('payment.erp.print', [$payment->id_payment, 'request']);
        $form = route('payment.erp.print', [$payment->id_payment, 'settlement']);
        $detail = $payment->details()->sole();
        $attachment = route('payment.erp.attachment', [$payment->id_payment, $detail->id_detail]);
        Storage::disk('local')->assertExists($detail->bukti_file);

        $this->get(route('payment.index'))->assertOk()->assertSee('Contoh tagihan ERP')
            ->assertSee('Cetak Form Pengajuan')->assertSee($requestForm)
            ->assertDontSee('Cetak Settlement')->assertDontSee('Siapkan Batch Pembayaran');
        $this->get($requestForm)->assertOk()->assertSee('Application Report Form');
        $this->assertDatabaseHas('erp_payment_workflows', [
            'payment_id' => $payment->id_payment, 'request_status' => 'submitted', 'batch_id' => null,
        ]);
        $this->get($attachment)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($otherManager)->get(route('payment.index'))->assertOk()->assertDontSee('Contoh tagihan ERP');
        $this->get($requestForm)->assertNotFound();
        $this->get($attachment)->assertNotFound();

        $decision = route('payment.erp.decision', $payment->id_payment);
        $batchInput = ['payments' => [$payment->id_payment], 'funding_account' => '111103', 'business_date' => '2026-12-08',
            'recipient_bank' => [$payment->id_payment => 'Bank uji']];
        $this->actingAs($finance)->postJson($decision, ['decision' => 'approve'])->assertForbidden();
        $this->postJson(route('payment.erp.batch.store'), $batchInput)->assertUnprocessable();
        $this->actingAs($director)->post($decision, ['decision' => 'approve'])->assertRedirect(route('payment.index'));
        $this->actingAs($manager)->post(route('payment.store'), array_replace($input, ['kategori_payment' => $routine->name]))
            ->assertRedirect(route('payment.index'));
        $second = PaymentPlan::whereKeyNot($payment->id_payment)->sole();
        $this->assertDatabaseHas('erp_payment_workflows', ['payment_id' => $second->id_payment,
            'request_status' => 'ready', 'request_approval_required' => false, 'request_director_id' => null]);

        $batchInput['payments'][] = $second->id_payment;
        $this->actingAs($finance)->get(route('payment.erp.batch.create'))->assertOk()->assertSee('Siapkan Batch Pembayaran');
        $this->post(route('payment.erp.batch.store'), $batchInput)->assertRedirect();
        $batch = DB::table('erp_payment_batches')->sole();
        $this->postJson(route('payment.erp.batch.store'), $batchInput)->assertUnprocessable();
        $this->assertDatabaseCount('erp_payment_batches', 1);
        $this->get($form)->assertOk()->assertSee('Bank uji')->assertSee('Settlement Form')->assertSee('portraitSettlement: true');
        $this->get(route('payment.erp.batch', ['batch' => $batch->id, 'print' => 1]))->assertOk()->assertSee('200,50')->assertSee('Mandiri IDR 3')->assertSee('Mandiri USD 2')
            ->assertSee('799,50');
        $balances = json_decode($batch->bank_balance_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('1000.0000', $balances['111103']['before']);
        $this->assertSame('799.5000', $balances['111103']['after']);
        $this->assertSame('100.0000', $balances['111202']['before']);
        $this->assertSame('100.0000', $balances['111202']['after']);
        $this->assertNull($balances['111202']['equivalent']);
        DB::table('journal_details')->where('journal_id', 'BANK-OPEN-TEST')->where('account_code', '111103')->update(['amount' => '9999.00']);
        $this->get(route('payment.erp.batch', ['batch' => $batch->id, 'print' => 1]))->assertOk()->assertSee('799,50');

        $approval = route('payment.erp.batch.decision', $batch->id);
        $this->actingAs($gm)->post($approval, ['decision' => 'authorize'])->assertStatus(409);
        $this->actingAs($director)->post($approval, ['decision' => 'approve'])->assertRedirect();
        $this->post($approval, ['decision' => 'authorize'])->assertForbidden();
        $this->actingAs($gm)->post($approval, ['decision' => 'authorize'])->assertRedirect();
        $this->get(route('payment.erp.batch', $batch->id))->assertOk()->assertSee('Diotorisasi General Manager');
        $this->assertDatabaseHas('erp_payment_batches', ['id' => $batch->id, 'director_id' => $director->id, 'authorizer_id' => $gm->id]);
        $this->assertDatabaseHas('transaksi_payment_plan', ['id_payment' => $payment->id_payment, 'status_payment' => 'PENGAJUAN']);
        $this->assertDatabaseCount('journal_headers', 2);
    }
}
