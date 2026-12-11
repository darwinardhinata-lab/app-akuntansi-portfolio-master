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
            'kategori_payment' => $ordinary->name, 'request_initial_approval' => '1', 'vendor_toko' => 'Vendor Example', 'penerima_pj' => 'Recipient Example',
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
        config([
            'payment_plan_erp.translation.display_enabled' => true,
            'payment_plan_erp.translation.office_url' => 'https://example-device.example-tailnet.ts.net',
            'payment_plan_erp.translation.office_api_key' => '',
            'payment_plan_erp.translation.chinese_target' => 'zh-Hans',
        ]);
        \Illuminate\Support\Facades\Http::fake(static fn (\Illuminate\Http\Client\Request $request) =>
            $request['source'] === 'auto' ? \Illuminate\Support\Facades\Http::response(['translatedText' => match ($request['q']) {
                'Contoh tagihan ERP' => '账单样本',
                'Jasa tes' => '测试服务',
            }]) : null
        );
        $this->withSession(['locale' => 'zh_CN'])->get(route('payment.index'))
            ->assertOk()->assertSee('账单样本')->assertSee('测试服务');
        $this->assertSame('Contoh tagihan ERP', $payment->fresh()->keterangan);
        $this->assertSame('Jasa tes', $detail->fresh()->keterangan);
        $this->withSession(['locale' => 'id']);
        config([
            'payment_plan_erp.translation.display_enabled' => false,
            'payment_plan_erp.translation.office_url' => '',
            'payment_plan_erp.translation.office_api_key' => '',
            'payment_plan_erp.translation.chinese_target' => 'zh',
            'payment_plan_erp.translation.enabled' => true,
            'payment_plan_erp.translation.url' => '',
        ]);
        \Illuminate\Support\Facades\Http::fake(static function (\Illuminate\Http\Client\Request $request) {
            $prefix = $request['target'] === 'zh' ? '译文 ' : 'Translation ';
            return \Illuminate\Support\Facades\Http::response([
                'translatedText' => array_map(static fn ($text) => $prefix.$text, $request['q']),
            ]);
        });
        $this->get($requestForm)->assertOk()->assertSee('Application Report Form')
            ->assertViewHas('translations', static fn ($value) => $value['complete']
                && str_starts_with($value['fields']['subject']['zh_CN'], '译文'));
        $this->assertDatabaseHas('erp_payment_workflows', [
            'payment_id' => $payment->id_payment, 'request_status' => 'submitted', 'batch_id' => null,
        ]);
        $administrator = $actor([]);
        $administrator->forceFill(['role' => 'ADMIN'])->save();
        $this->actingAs($administrator)->from(route('divisi.edit', $division->id_divisi))
            ->put(route('divisi.update', $division->id_divisi), [
                'kode_divisi' => $division->kode_divisi, 'nama_divisi' => 'Operasional Baru', 'status_aktif' => '1',
            ])->assertRedirect(route('divisi.edit', $division->id_divisi))->assertSessionHasErrors('nama_divisi');
        $this->assertSame('Operasional', $division->fresh()->nama_divisi);
        $this->actingAs($manager);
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
        $this->actingAs($manager)->post(route('payment.store'), array_replace($input, ['kategori_payment' => $routine->name, 'request_initial_approval' => '0']))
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
        $this->get($form)->assertOk()->assertSee('Bank uji')->assertSee('Settlement Form')->assertSee('portraitSettlement: true')
            ->assertViewHas('translations', static fn ($value) => $value['complete']
                && str_starts_with($value['fields']['line-0']['en'], 'Translation'));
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

    public function test_direct_idr_batch_confirms_bank_proof_and_posts_exactly_once_to_the_erp_ledger(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-09 14:00:00', 'Asia/Jakarta'));
        config([
            'payment_plan_erp.enabled' => true, 'payment_plan_erp.accounting_enabled' => true,
            'platform.period_lock_enabled' => true, 'platform.posting_intents_enabled' => true,
            'payment_plan_v33.posting' => false, 'platform.legacy_sync_enabled' => false, 'customs.enabled' => false,
        ]);
        Storage::fake('local');
        $company = Company::create(['code' => 'MGI', 'name' => 'MGI']);
        $division = MasterDivisi::create(['kode_divisi' => 'FIN', 'nama_divisi' => 'Finance']);
        $category = PaymentCategory::active()->where('name', 'PEMBELIAN & OPERASIONAL')->sole();
        config(['payment_plan_erp.direct_expense_category_ids' => [$category->id]]);
        $actors = [];
        foreach ([Workflow::MANAGER, Workflow::DIRECTOR, Workflow::FINANCE, Workflow::GM, Workflow::ACCOUNTANT] as $code) {
            $role = Role::create(['code' => $code, 'name' => $code]);
            $user = User::factory()->create(['id_divisi' => $division->id_divisi]);
            $user->companies()->attach($company->id, ['is_default' => true]);
            $user->platformRoles()->attach($role->id, ['company_id' => $company->id]);
            $actors[$code] = $user;
        }
        $finance = $actors[Workflow::FINANCE];
        $finance->platformRoles()->attach(Role::where('code', Workflow::ACCOUNTANT)->value('id'), ['company_id' => $company->id]);
        DB::table('accounts')->insert([
            ['account_code' => '111103', 'account_name' => 'Mandiri IDR 3', 'coa_type' => 'Cash & Bank',
                'normal_balance' => 'DEBET', 'report_pos' => 'NERACA'],
            ['account_code' => '620001', 'account_name' => 'Beban jasa', 'coa_type' => 'Beban',
                'normal_balance' => 'DEBET', 'report_pos' => 'LABA RUGI'],
            ['account_code' => '111202', 'account_name' => 'Mandiri USD 2', 'coa_type' => 'Cash & Bank',
                'normal_balance' => 'DEBET', 'report_pos' => 'NERACA'],
            ['account_code' => '620002', 'account_name' => 'Beban ATK', 'coa_type' => 'Beban',
                'normal_balance' => 'DEBET', 'report_pos' => 'LABA RUGI'],
        ]);

        $request = [
            'id_divisi' => $division->id_divisi,
            'tgl_pengajuan' => '2026-12-09', 'kategori_payment' => $category->name,
            'vendor_toko' => 'Contoh', 'penerima_pj' => 'Contoh', 'keterangan' => 'Jasa langsung',
            'items' => [['keterangan' => 'Jasa langsung', 'qty' => 1, 'harga_satuan' => '100.25']],
        ];
        $this->actingAs($actors[Workflow::MANAGER])->post(route('payment.store'), $request)
            ->assertRedirect(route('payment.index'))->assertSessionHasNoErrors();
        $payment = PaymentPlan::query()->sole();
        $this->assertDatabaseHas('erp_payment_workflows', [
            'payment_id' => $payment->id_payment, 'request_status' => 'ready', 'request_approval_required' => false,
        ]);
        $this->actingAs($actors[Workflow::DIRECTOR])->postJson(route('payment.erp.decision', $payment->id_payment), ['decision' => 'approve'])
            ->assertConflict();
        $batchInput = ['payments' => [$payment->id_payment], 'funding_account' => '111103', 'business_date' => '2026-12-09'];
        $this->actingAs($finance)->postJson(route('payment.erp.batch.store'), $batchInput)->assertUnprocessable();
        $batchInput['expense_coa'] = [$payment->id_payment => '620001'];
        $this->postJson(route('payment.erp.batch.store'), $batchInput)
            ->assertUnprocessable()->assertJsonValidationErrors('direct_operating_expense');
        $batchInput['direct_operating_expense'] = [$payment->id_payment => '0'];
        $this->postJson(route('payment.erp.batch.store'), $batchInput)
            ->assertUnprocessable()->assertJsonValidationErrors('direct_operating_expense.'.$payment->id_payment);
        $batchInput['direct_operating_expense'] = [$payment->id_payment => '1'];
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('DATE_FORMAT', fn ($date, $format) => substr($date, 0, 7), 2);
        }
        $planRoute = route('payment.erp.requests.accounts', $payment->id_payment);
        $planState = fn () => DB::table('erp_payment_workflows')->where('payment_id', $payment->id_payment)->firstOrFail();
        $plan = ['revision' => Workflow::accountPlanRevision($planState()), 'funding_account' => '111202', 'expense_coa' => '620001'];
        $this->actingAs($actors[Workflow::MANAGER])->get(route('payment.index'))->assertOk()->assertDontSee($planRoute);
        $this->patchJson($planRoute, $plan)->assertForbidden();

        $submitter = $actors[Workflow::MANAGER];
        $financeRole = Role::where('code', Workflow::FINANCE)->value('id');
        $submitter->platformRoles()->attach($financeRole, ['company_id' => $company->id]);
        $this->get(route('payment.index'))->assertOk()->assertDontSee($planRoute);
        $this->patchJson($planRoute, $plan)->assertForbidden();

        $submitter->forceFill(['role' => 'ADMIN'])->save();
        $this->get(route('payment.index'))->assertOk()->assertSee($planRoute);
        $this->from(route('payment.index'))->patch($planRoute, array_replace($plan, ['funding_account' => '111103']))
            ->assertRedirect(route('payment.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('erp_payment_workflows', [
            'payment_id' => $payment->id_payment, 'planned_funding_account' => '111103', 'planned_expense_coa' => '620001',
        ]);
        $this->postJson(route('payment.erp.batch.store'), $batchInput)->assertForbidden();

        $plan['revision'] = Workflow::accountPlanRevision($planState());
        $this->actingAs($finance)->get(route('payment.index'))->assertOk()->assertSee($planRoute)
            ->assertSee('Mandiri IDR 3')->assertSee('Mandiri USD 2')->assertSee('620002');
        $this->patchJson($planRoute, array_replace($plan, ['expense_coa' => '111103']))
            ->assertUnprocessable()->assertJsonValidationErrors('expense_coa');
        $this->patchJson($planRoute, array_replace($plan, ['funding_account' => '111101']))
            ->assertUnprocessable()->assertJsonValidationErrors('funding_account');
        $this->from(route('payment.index'))->patch($planRoute, $plan)->assertRedirect(route('payment.index'));
        $this->assertDatabaseHas('erp_payment_workflows', [
            'payment_id' => $payment->id_payment, 'planned_funding_account' => '111202', 'planned_expense_coa' => '620001',
        ]);
        $this->get(route('payment.erp.batch.create'))->assertOk()->assertSee(__('payment_account_plan.usd_planning'));
        $this->postJson(route('payment.erp.batch.store'), $batchInput)
            ->assertUnprocessable()->assertJsonValidationErrors('funding_account');
        $this->postJson(route('payment.erp.batch.store'), array_replace($batchInput, ['funding_account' => '111202']))
            ->assertUnprocessable()->assertJsonValidationErrors('funding_account');
        $this->patchJson($planRoute, $plan)->assertConflict();

        $plan['revision'] = Workflow::accountPlanRevision($planState());
        $plan['funding_account'] = '111103';
        $this->patch($planRoute, $plan)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson(route('payment.erp.batch.store'), array_replace($batchInput, [
            'expense_coa' => [$payment->id_payment => '620002'],
        ]))->assertUnprocessable()->assertJsonValidationErrors('expense_coa');
        unset($batchInput['expense_coa']);
        $this->post(route('payment.erp.batch.store'), $batchInput)->assertRedirect()->assertSessionHasNoErrors();
        $plan['revision'] = Workflow::accountPlanRevision($planState());
        $this->patchJson($planRoute, $plan)->assertConflict();
        $batch = DB::table('erp_payment_batches')->value('id');
        $args = ['batch' => $batch, 'payment' => $payment->id_payment];
        $decision = route('payment.erp.batch.decision', $batch);
        $confirm = route('payment.erp.confirm', $args);
        $preview = route('payment.erp.posting.preview', $args);
        $post = route('payment.erp.posting.store', $args);
        $proof = route('payment.erp.proof', $args);
        $confirmation = fn (array $overrides = []) => array_replace([
            'version' => '0', 'amount' => '100.25', 'paid_date' => '2026-12-09', 'bank_reference' => 'BANK-UJI-001',
            'proof' => UploadedFile::fake()->createWithContent('transfer.pdf', "%PDF-1.4\n%%EOF"),
        ], $overrides);

        $this->post($confirm, $confirmation())->assertStatus(409);
        $this->actingAs($actors[Workflow::DIRECTOR])->get(route('payment.erp.batch', $batch))
            ->assertOk()->assertSee('COA Beban 620001')->assertSee('Beban operasional langsung');
        $this->post($decision, ['decision' => 'approve'])->assertRedirect();
        $this->actingAs($actors[Workflow::GM])->post($decision, ['decision' => 'authorize'])->assertRedirect();
        $this->post($confirm, $confirmation())->assertForbidden();
        $this->actingAs($finance)->post($confirm, $confirmation(['amount' => '100.00']))->assertStatus(409);
        $this->post($confirm, $confirmation())->assertRedirect();
        $this->post($confirm, $confirmation())->assertRedirect();
        $this->post($confirm, $confirmation(['bank_reference' => 'OTHER-REF']))->assertStatus(409);
        $this->assertDatabaseCount('erp_payment_confirmations', 1);
        $this->assertDatabaseCount('journal_headers', 0);
        $this->assertDatabaseHas('transaksi_payment_plan', ['id_payment' => $payment->id_payment, 'status_payment' => 'PAID']);
        $stored = DB::table('erp_payment_confirmations')->sole();
        $this->assertSame([$stored->proof_path], Storage::disk('local')->allFiles('erp-bank-proof'));
        $this->get($preview)->assertForbidden();
        $this->actingAs($actors[Workflow::ACCOUNTANT])->get($proof)->assertOk();
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('DATE_FORMAT', fn ($date, $format) => substr($date, 0, 7), 2);
        }
        $this->get(route('payment.index', ['status_payment' => 'paid']))->assertOk()->assertSee($preview);
        $token = $this->get($preview)->assertOk()->assertSee('620001')->assertSee('111103')->viewData('token');
        $this->assertDatabaseCount('journal_headers', 0);
        DB::table('accounting_periods')->insert(['month' => '2026-12', 'closed' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->post($post, ['version' => 1, 'token' => $token])->assertStatus(409);
        DB::table('accounting_periods')->where('month', '2026-12')->update(['closed' => false]);
        $this->post($post, ['version' => 1, 'token' => str_repeat('a', 64)])->assertStatus(409);
        $original = Storage::disk('local')->get($stored->proof_path);
        Storage::disk('local')->put($stored->proof_path, 'changed');
        $this->post($post, ['version' => 1, 'token' => $token])->assertStatus(409);
        $this->assertDatabaseCount('journal_headers', 0);
        Storage::disk('local')->put($stored->proof_path, $original);
        $this->post($post, ['version' => 1, 'token' => $token])->assertRedirect();
        $this->post($post, ['version' => 1, 'token' => $token])->assertRedirect();
        $this->assertDatabaseCount('journal_headers', 1);
        $this->assertDatabaseCount('journal_details', 2);
        $this->assertDatabaseHas('journal_details', ['account_code' => '620001', 'position' => 'DEBET', 'amount' => '100.25']);
        $this->assertDatabaseHas('journal_details', ['account_code' => '111103', 'position' => 'KREDIT', 'amount' => '100.25']);
        $this->assertDatabaseHas('transaksi_payment_plan', ['id_payment' => $payment->id_payment, 'status_payment' => 'POSTED']);
        $this->assertDatabaseHas('accounting_posting_intents', ['source_type' => 'ERP_PAYMENT_PLAN', 'source_id' => (string) $payment->id_payment, 'journal_id' => DB::table('journal_headers')->value('journal_id')]);
    }

    public function test_native_toolbar_and_csv_respect_division_scope_and_retry_without_duplicates(): void
    {
        config(['payment_plan_erp.enabled' => true, 'platform.legacy_sync_enabled' => false, 'customs.enabled' => false]);
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('DATE_FORMAT', fn ($date, $format) => substr($date, 0, 7), 2);
        }
        $company = Company::create(['code' => 'MGI', 'name' => 'MGI']);
        $division = MasterDivisi::create(['kode_divisi' => 'TEST-OPS', 'nama_divisi' => 'Operasional']);
        $other = MasterDivisi::create(['kode_divisi' => 'TEST-WH', 'nama_divisi' => 'Gudang']);
        $role = Role::create(['code' => Workflow::MANAGER, 'name' => 'Manager Divisi']);
        $manager = User::factory()->create(['id_divisi' => $division->id_divisi]);
        $manager->companies()->attach($company->id, ['is_default' => true]);
        $manager->platformRoles()->attach($role->id, ['company_id' => $company->id]);
        $otherManager = User::factory()->create(['id_divisi' => $other->id_divisi]);
        $otherManager->companies()->attach($company->id, ['is_default' => true]);
        $otherManager->platformRoles()->attach($role->id, ['company_id' => $company->id]);
        $category = PaymentCategory::active()->where('name', 'PEMBELIAN & OPERASIONAL')->sole();
        $header = "id_divisi;tgl_pengajuan;kategori_payment;vendor_toko;penerima_pj;rekening_va;nominal;keterangan\n";
        $contents = $header.$division->id_divisi.';2026-12-09;'.$category->name.";VENDOR UJI BARU;Pemohon;1;120.25;Impor uji\n";
        $file = fn (string $csv = '') => UploadedFile::fake()->createWithContent('pengajuan.csv', $csv ?: $contents);
        $this->actingAs($manager)->get(route('payment.index'))->assertOk()
            ->assertSee('Export')->assertSee('Posting Jurnal')->assertSee('erpImportModal')
            ->assertSee(route('payment.create'))->assertDontSee(route('payment.erp.employee'))->assertDontSeeText('Form Karyawan');
        $this->get(route('payment.erp.employee'))->assertOk()->assertSee('Form Karyawan');
        $this->get(route('payment.erp.template'))->assertOk();
        $this->post(route('payment.erp.import'), ['file_csv' => $file()])->assertRedirect(route('payment.index'));
        $this->post(route('payment.erp.import'), ['file_csv' => $file()])->assertRedirect(route('payment.index'));
        $this->assertDatabaseCount('erp_payment_workflows', 1);
        $this->assertDatabaseHas('transaksi_payment_plan', ['status_payment' => 'PENGAJUAN', 'nominal' => '120.25']);
        $this->assertDatabaseHas('erp_payment_workflows', ['request_status' => 'ready', 'request_approval_required' => false]);
        $mixed = $contents.$other->id_divisi.';2026-12-09;'.$category->name.";VENDOR LAIN;Pemohon;1;1.00;Di luar divisi\n";
        $this->post(route('payment.erp.import'), ['file_csv' => $file($mixed)])->assertForbidden();
        $this->assertDatabaseCount('erp_payment_workflows', 1);

        $export = route('payment.erp.export', $category->cash_bank_flow === 'KAS_BANK' ? 'kas-bank' : 'worklist');
        $this->assertStringContainsString('VENDOR UJI BARU', $this->get($export)->assertOk()->streamedContent());
        $this->actingAs($otherManager);
        $this->assertStringNotContainsString('VENDOR UJI BARU', $this->get($export)->assertOk()->streamedContent());
        $this->get(route('payment.public_form'))->assertNotFound();
    }

    public function test_company_administrator_can_open_all_payment_plan_actions_and_submit_for_active_divisions(): void
    {
        config(['payment_plan_erp.enabled' => true, 'payment_plan_erp.accounting_enabled' => true,
            'platform.legacy_sync_enabled' => false, 'customs.enabled' => false]);
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('DATE_FORMAT', fn ($date, $format) => substr($date, 0, 7), 2);
        }
        $company = Company::create(['code' => 'MGI', 'name' => 'MGI']);
        $finance = MasterDivisi::create(['kode_divisi' => 'FAT-TEST', 'nama_divisi' => 'Finance Aktif']);
        $warehouse = MasterDivisi::create(['kode_divisi' => 'WH-TEST', 'nama_divisi' => 'Gudang Aktif']);
        $inactive = MasterDivisi::create(['kode_divisi' => 'OFF-TEST', 'nama_divisi' => 'Divisi Diarsipkan', 'status_aktif' => false]);
        $admin = User::factory()->create(['role' => 'ADMIN', 'id_divisi' => null]);
        $this->actingAs($admin)->get(route('payment.create'))->assertStatus(409);
        $admin->companies()->attach($company->id, ['is_default' => true]);

        $this->get(route('payment.index'))->assertOk()
            ->assertSee(route('payment.create'))->assertDontSee(route('payment.erp.employee'))->assertDontSeeText('Form Karyawan')
            ->assertSee(route('payment.erp.batch.create'))->assertSee(route('payment.index', ['status_payment' => 'paid']));
        $this->get(route('payment.create'))->assertOk()->assertSee('Finance Aktif')->assertSee('Gudang Aktif')
            ->assertDontSee('Divisi Diarsipkan');
        $this->get(route('payment.erp.template'))->assertOk();
        $this->get(route('payment.erp.employee'))->assertOk()->assertSee('Form Karyawan');
        foreach ([
            'zh_CN' => ['搜索、选择或输入供应商名称', '保存申请', '申请附件', '选择文件', '未选择文件', '年/月/日', '件'],
            'en' => ['Search, select, or type a supplier', 'Save Request', 'Request Attachments', 'Choose File', 'No file selected', 'mm/dd/yyyy', 'Pcs'],
            'id' => ['Cari, pilih, atau ketik nama pemasok', 'Simpan Pengajuan', 'Lampiran Pengajuan', 'Pilih File', 'Tidak ada file dipilih', 'hh/bb/tttt', 'Pcs'],
        ] as $locale => [$vendor, $save, $attachments, $picker, $empty, $date, $unit]) {
            $form = $this->withSession(['locale' => $locale])->get(route('payment.create'))->assertOk();
            foreach ([$save, $attachments, $picker, $empty, $date] as $text) {
                $form->assertSeeText($text);
            }
            $form->assertSee('placeholder="'.$vendor.'"', false)
                ->assertSee('placeholder="'.$unit.'"', false)
                ->assertSee('name="items[__IDX__][bukti_file]"', false)
                ->assertSee('name="request_attachments[]"', false);
            if ($locale !== 'id') {
                $form->assertDontSeeText('Simpan Pengajuan')->assertDontSeeText('Lampiran Pengajuan');
            }
        }
        $this->get(route('payment.erp.batch.create'))->assertOk();
        $category = PaymentCategory::active()->where('name', 'PEMBELIAN & OPERASIONAL')->sole();
        $payload = [
            'id_divisi' => $warehouse->id_divisi, 'tgl_pengajuan' => '2026-12-09', 'kategori_payment' => $category->name,
            'vendor_toko' => 'Vendor Uji Admin', 'penerima_pj' => 'Pemohon Uji',
            'items' => [['keterangan' => 'Beban Uji', 'nominal' => '10.25']],
        ];
        $this->post(route('payment.store'), $payload)->assertRedirect(route('payment.index'))->assertSessionHasNoErrors();
        $payment = PaymentPlan::query()->sole();
        $this->assertSame($warehouse->id_divisi, (int) $payment->id_divisi);
        $this->assertDatabaseHas('erp_payment_workflows', ['payment_id' => $payment->id_payment, 'requester_id' => $admin->id]);
        $this->postJson(route('payment.store'), array_replace($payload, ['id_divisi' => $inactive->id_divisi]))->assertForbidden();
        $this->postJson(route('payment.erp.decision', $payment->id_payment), ['decision' => 'approve'])->assertForbidden();

        $staff = User::factory()->create(['role' => 'STAFF', 'id_divisi' => $finance->id_divisi]);
        $staff->companies()->attach($company->id, ['is_default' => true]);
        $this->actingAs($staff)->get(route('payment.create'))->assertForbidden();
    }

    public function test_request_documents_can_be_previewed_replaced_and_deleted_before_approval(): void
    {
        config(['payment_plan_erp.enabled' => true, 'platform.legacy_sync_enabled' => false, 'customs.enabled' => false]);
        Storage::fake('local');
        $company = Company::create(['code' => 'MGI', 'name' => 'MGI']);
        $division = MasterDivisi::create(['kode_divisi' => 'ATT-OPS', 'nama_divisi' => 'Operasional Lampiran']);
        $category = PaymentCategory::active()->where('name', 'PEMBELIAN & OPERASIONAL')->sole();
        $manager = User::factory()->create(['role' => 'ADMIN']);
        $director = User::factory()->create(['role' => 'STAFF']);
        foreach ([$manager, $director] as $actor) {
            $actor->companies()->attach($company->id, ['is_default' => true]);
        }
        $role = Role::create(['code' => Workflow::DIRECTOR, 'name' => 'Director']);
        $director->platformRoles()->attach($role->id, ['company_id' => $company->id]);
        $pdf = static fn ($name) => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n".$name."\n%%EOF");
        $form = $this->actingAs($manager)->get(route('payment.create'))->assertOk()->assertSee('Lampiran Pengajuan');
        if (ini_parse_quantity(ini_get('upload_max_filesize')) <= 0) {
            $form->assertSee('masing-masing 5 MB')->assertDontSee('masing-masing 0 MB');
        }
        $this->post(route('payment.store'), [
            'id_divisi' => $division->id_divisi, 'tgl_pengajuan' => '2026-12-09', 'kategori_payment' => $category->name,
            'vendor_toko' => 'Vendor Uji', 'penerima_pj' => 'Pemohon Uji',
            'items' => [['keterangan' => 'Beban', 'nominal' => '10.25']],
            'request_initial_approval' => '1',
            'request_attachments' => [$pdf('invoice.pdf'), $pdf('nota.pdf')],
        ])->assertRedirect(route('payment.index'))->assertSessionHasNoErrors();
        $payment = PaymentPlan::query()->sole()->id_payment;
        $rows = DB::table('erp_payment_request_attachments')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $first = $rows[0];
        $args = [$payment, $first->id];
        $index = route('payment.erp.request-attachments.index', $payment);
        $preview = route('payment.erp.request-attachments.preview', $args);
        $replace = route('payment.erp.request-attachments.replace', $args);
        $delete = route('payment.erp.request-attachments.delete', [$payment, $rows[1]->id]);
        $print = route('payment.erp.print', [$payment, 'request']);
        $this->get($index)->assertOk()->assertSee('invoice.pdf')->assertSee('Ganti File');
        $this->get($preview)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($print)->assertOk()->assertSee('invoice.pdf')->assertSee('nota.pdf');
        $this->actingAs($director)->patch($replace, ['attachment' => $pdf('forbidden.pdf')])->assertForbidden();
        $this->actingAs($manager)->patch($replace, ['attachment' => $pdf('invoice-revisi.pdf')])->assertRedirect($index);
        Storage::disk('local')->assertMissing($first->path);
        $this->delete($delete)->assertRedirect($index);
        Storage::disk('local')->assertMissing($rows[1]->path);
        $this->get($print)->assertOk()->assertSee('invoice-revisi.pdf')->assertDontSee('nota.pdf');
        $this->actingAs($director)->post(route('payment.erp.decision', $payment), ['decision' => 'approve'])->assertRedirect();
        $this->actingAs($manager)->patch($replace, ['attachment' => $pdf('locked.pdf')])->assertStatus(409);
        $this->assertDatabaseCount('erp_payment_request_attachments', 1);
    }
}
