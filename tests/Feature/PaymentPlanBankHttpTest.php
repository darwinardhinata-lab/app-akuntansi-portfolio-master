<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PaymentPlanBankHttpTest extends TestCase
{
    use RefreshDatabase;

    public static function paymentCases(): array { return ['direct service' => [false], 'partial AP invoice' => [true], 'per-settlement expense' => [false, true]]; }

    #[\PHPUnit\Framework\Attributes\DataProvider('paymentCases')]
    public function test_actual_bank_http_flow_with_private_evidence_reaches_single_erp_journal(bool $ap, bool $perSettlementExpense = false): void
    {
        Storage::fake('local');
        config(['payment_plan_v33.enabled' => true, 'payment_plan_v33.bank_workflow' => true,
            'payment_plan_v33.reservations' => true, 'payment_plan_v33.posting' => true, 'platform.posting_intents_enabled' => true,
            'platform.legacy_sync_enabled' => false, 'customs.enabled' => false]);
        $company = Company::create(['code' => 'MGI', 'name' => 'MGI', 'base_currency' => 'IDR', 'active' => true]);
        $users = [];
        foreach (['req' => 'REQUESTER', 'dir' => 'DIRECTOR', 'fs' => 'FINANCE_STAFF', 'mk' => 'MAKER', 'gm' => 'GENERAL_MANAGER', 'acc' => 'ACCOUNTANT'] as $key => $code) {
            $users[$key] = User::factory()->create();
            $users[$key]->companies()->attach($company->id, ['is_default' => true]);
            $role = Role::create(['code' => 'PPL_'.$code, 'name' => $code]);
            $users[$key]->platformRoles()->attach($role->id, ['company_id' => $company->id]);
        }
        $settings = ['version' => 1, 'accounts' => [['id' => 'idr3', 'name' => 'Synthetic bank', 'number' => 'TEST-ONLY', 'currency' => 'IDR', 'payment' => true, 'opening' => '500.00', 'asOf' => '2026-01-01']], 'receipts' => [], 'cash' => ['opening' => null, 'asOf' => null], 'cashReceipts' => []];
        DB::table('ppl_financial_contexts')->insert(['company_id' => $company->id, 'settings' => json_encode($settings)]);
        foreach (['expense' => '610001', 'bank.idr3' => '111003'] as $key => $code) {
            DB::table('accounts')->insert(['account_code' => $code, 'account_name' => 'Fixture '.$key, 'coa_type' => 'Other', 'normal_balance' => 'DEBET', 'report_pos' => 'NERACA']);
            DB::table('company_coa_mappings')->insert(['company_id' => $company->id, 'semantic_key' => 'ppl.'.$key, 'account_code' => $code, 'active' => true]);
        }
        $expenseCode = $perSettlementExpense ? '620017' : '610001';
        if ($perSettlementExpense) {
            config(['payment_plan_v33.expense_coa_per_settlement' => true]);
            DB::table('accounts')->insert([
                ['account_code' => '620017', 'account_name' => 'Office service', 'coa_type' => 'Beban Administrasi & Umum', 'normal_balance' => 'DEBET', 'report_pos' => 'LABA RUGI'],
                ['account_code' => '620018', 'account_name' => 'Delivery expense', 'coa_type' => 'Beban Penjualan', 'normal_balance' => 'DEBET', 'report_pos' => 'LABA RUGI'],
            ]);
        }
        $billId = null;
        config(['payment_plan_v33.erp_bank_balance' => true]);
        DB::table('accounts')->insert(['account_code' => '211001', 'account_name' => 'Fixture payable', 'coa_type' => 'Other', 'normal_balance' => 'KREDIT', 'report_pos' => 'NERACA']);
        \App\Support\PostingService::post(['transaction_date' => '2025-12-31'], [
            ['account_code' => '111003', 'position' => 'DEBET', 'amount' => '500.00'], ['account_code' => '211001', 'position' => 'KREDIT', 'amount' => '500.00'],
        ]);
        $settings['erp_cutoff'] = '2026-01-01';
        DB::table('ppl_financial_contexts')->where('company_id', $company->id)->update(['settings' => json_encode($settings, JSON_THROW_ON_ERROR)]);
        $baselineJournals = 1;
        if ($ap) {
            config(['payment_plan_v33.ap_allocations' => true]);
            $source = \App\Support\PostingService::post(['transaction_date' => '2026-01-01'], [
                ['account_code' => '610001', 'position' => 'DEBET', 'amount' => '200.50'], ['account_code' => '211001', 'position' => 'KREDIT', 'amount' => '200.50'],
            ]);
            $billId = DB::table('purchase_bills')->insertGetId(['bill_number' => 'HTTP-AP', 'bill_date' => '2026-01-01', 'vendor_name' => 'AP supplier', 'credit_account' => '211001', 'grand_total' => '200.50', 'journal_id' => $source->getKey(), 'payment_status' => 'UNPAID']);
            $baselineJournals = 2;
        }
        config(['platform.filament_enabled' => true]);
        $this->seed(\Database\Seeders\PlatformPermissionSeeder::class);
        Role::where('code', 'PPL_REQUESTER')->firstOrFail()->permissions()->syncWithoutDetaching(
            \App\Modules\Platform\Models\Permission::where('code', 'erp.panel.access')->pluck('id'));
        $this->actingAs($users['req'])->get(route('payment-plan-v33.workspace'))->assertRedirect('/erp-panel/bank-payments');
        $screen = $this->get('/erp-panel/bank-payments')->assertOk()->assertSee('newBankRequest')->assertSee('bankInbox');
        if (getenv('R1_UI_CAPTURE') && !$ap) file_put_contents(getenv('R1_UI_CAPTURE').'/screen.html', $screen->getContent());
        $id = '404533da-f658-4f80-afc9-7e438ed4a529';
        $requestInput = ['id' => $id, 'payee' => 'Synthetic supplier',
            'subject' => ['Jasa', 'Service', '服务'], 'purpose' => ['Uji', 'Test', '测试'], 'amount' => '100.25',
            'recipientBank' => 'Fixture', 'recipientAccount' => 'TEST', 'due' => now()->addDay()->toDateString()];
        if ($ap) $requestInput['purchaseBillId'] = $billId;
        $requestInput['lines'] = [
            ['description' => ['Item satu', 'First service', '服务一'], 'qty' => '2', 'unitPrice' => '25.00'],
            ['description' => ['Item dua', 'Second service', '服务二'], 'qty' => '1', 'unitPrice' => '50.25'],
        ];
        $bad = $requestInput; $bad['amount'] = '100.24';
        $this->postJson(route('payment-plan-v33.request'), $bad)->assertStatus(422)->assertJsonPath('error', 'line_total_mismatch');
        $tooMany = $requestInput; $tooMany['lines'] = array_fill(0, 51, $requestInput['lines'][0]);
        $this->postJson(route('payment-plan-v33.request'), $tooMany)->assertUnprocessable()->assertJsonValidationErrors('lines');
        $created = $this->postJson(route('payment-plan-v33.request'), $requestInput)->assertCreated()->json();
        $version = $created['version'];
        $this->get(route('payment-plan-v33.print', $id))->assertOk()
            ->assertSee('PT. Magicase Group Indonesia')->assertDontSee('BBW')
            ->assertSee($ap ? 'AP supplier' : 'Synthetic supplier')->assertSee('First service')->assertSee('Second service')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(route('payment-plan-v33.print', 'missing'))->assertNotFound();
        $this->get(route('payment-plan-v33.print', ['id' => $id, 'form' => 'request']))
            ->assertOk()->assertSee('data-form="request"', false)->assertSee('Application Report Form')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->get(route('payment-plan-v33.print', ['id' => $id, 'form' => 'settlement']))->assertNotFound();
        $this->get(route('payment-plan-v33.print', ['id' => $id, 'form' => 'unknown']))->assertNotFound();
        $outsider = User::factory()->create();
        $outsider->companies()->attach($company->id, ['is_default' => true]);
        $requesterRole = Role::where('code', 'PPL_REQUESTER')->firstOrFail();
        $outsider->platformRoles()->attach($requesterRole->id, ['company_id' => $company->id]);
        $this->actingAs($outsider)->get(route('payment-plan-v33.print', $id))->assertForbidden();
        $this->get(route('payment-plan-v33.print', ['id' => $id, 'form' => 'request']))->assertForbidden();
        $this->get(route('payment-plan-v33.print', ['id' => $id, 'form' => 'settlement']))->assertForbidden();
        $this->actingAs($users['req']);
        $this->getJson(route('payment-plan-v33.purchase-bills'))->assertStatus($ap ? 403 : 404);
        if ($ap) {
            $this->actingAs($users['fs'])->getJson(route('payment-plan-v33.purchase-bills', ['q' => 'HTTP-AP']))
                ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.residual', '200.50');
            $this->getJson(route('payment-plan-v33.purchase-bills', ['q' => 'not-present']))->assertOk()->assertJsonPath('total', 0);
            $this->getJson(route('payment-plan-v33.purchase-bills', ['page' => 0]))->assertUnprocessable();
            foreach (range(1, 21) as $index) {
                DB::table('purchase_bills')->insert(['bill_number' => 'LOOKUP-'.$index, 'bill_date' => '2026-01-01', 'vendor_name' => 'Pagination supplier',
                    'credit_account' => '211001', 'grand_total' => '200.50', 'journal_id' => $source->getKey(), 'payment_status' => 'UNPAID']);
            }
            $this->getJson(route('payment-plan-v33.purchase-bills', ['q' => 'Pagination supplier', 'page' => 2]))
                ->assertOk()->assertJsonPath('total', 21)->assertJsonPath('lastPage', 2)->assertJsonCount(1, 'items');
        }
        $action = function ($who, $name, $input) use (&$version, $users, $id) {
            $response = $this->actingAs($users[$who])->postJson(route('payment-plan-v33.action'), [
                'id' => $id, 'version' => $version, 'mutationId' => 'http-bank-'.$name, 'action' => $name, 'input' => $input,
            ])->assertOk()->json();
            $version = $response['version'];
            return $response;
        };
        $photo = $this->actingAs($users['req'])->post(route('payment-plan-v33.attachment'), [
            'id' => $id, 'version' => $version, 'kind' => 'request',
            'file' => UploadedFile::fake()->createWithContent('receipt.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jS9kAAAAASUVORK5CYII=')),
        ])->assertOk()->json();
        $version = $photo['version'];
        if (getenv('R1_UI_CAPTURE') && !$ap) file_put_contents(getenv('R1_UI_CAPTURE').'/photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jS9kAAAAASUVORK5CYII='));
        $draftPrint = $this->actingAs($users['req'])->get(route('payment-plan-v33.print', $id))->assertOk()
            ->assertSee(__('bank_payment.manual_signature_note'))->assertSee(__('bank_payment.signature_states.missing'))
            ->assertSee('data-signature-slot="request_director" data-workflow-recorded="false"', false)
            ->assertSee('data-signature-slot="general_manager" data-workflow-recorded="false"', false);
        $this->assertSame(6, substr_count($draftPrint->getContent(), 'class="manual-space"'));
        $action('req', 'submit', []);
        $action('dir', 'approve_request', ['checked' => true]);
        $upload = function ($kind) use (&$version, $id, $users) {
            $response = $this->actingAs($users['fs'])->post(route('payment-plan-v33.attachment'), [
                'id' => $id, 'version' => $version, 'kind' => $kind,
                'file' => UploadedFile::fake()->createWithContent($kind.'.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF"),
            ])->assertOk()->json();
            $version = $response['version'];
            return $response;
        };
        $upload('settlement');
        if ($perSettlementExpense) {
            $this->getJson(route('payment-plan-v33.data'))->assertOk()
                ->assertJsonPath('expenseAccounts.0.account_code', '620017')
                ->assertJsonPath('expenseAccounts.1.account_code', '620018')
                ->assertJsonCount(2, 'expenseAccounts');
            $this->postJson(route('payment-plan-v33.action'), [
                'id' => $id, 'version' => $version, 'mutationId' => 'invalid-expense-account',
                'action' => 'prepare_settlement',
                'input' => ['checked' => true, 'base' => '100.25', 'coa' => '111003', 'sourceId' => 'idr3'],
            ])->assertUnprocessable()->assertJsonPath('error', 'invalid_settlement_expense_account');
        }
        $action('fs', 'prepare_settlement', ['checked' => true, 'base' => '100.25', 'coa' => $expenseCode, 'sourceId' => 'idr3']);
        $approved = $action('dir', 'approve_settlement', ['checked' => true]);
        $this->get(route('payment-plan-v33.print', ['id' => $id, 'form' => 'settlement']))
            ->assertOk()->assertSee('data-form="settlement"', false)->assertSee('Settlement Form')
            ->assertSee('settlement.pdf')->assertSee('receipt.png');
        $this->get(route('payment-plan-v33.print', ['id' => $id, 'form' => 'request']))
            ->assertOk()->assertSee('receipt.png')->assertDontSee('settlement.pdf');
        $this->assertSame(1, $approved['request']['accountingApproval']['basis']['settings_version']);
        if ($perSettlementExpense) {
            $this->assertSame($expenseCode, $approved['request']['accountingApproval']['basis']['expense_account']['account_code']);
            config(['payment_plan_v33.expense_coa_per_settlement' => false]);
        }

        $context = DB::table('ppl_financial_contexts')->where('company_id', $company->id);
        $context->update(['settings' => json_encode(array_replace($settings, ['version' => 2]), JSON_THROW_ON_ERROR)]);
        foreach (['id', 'en', 'zh_CN'] as $locale) {
            $this->withSession(['locale' => $locale])->get(route('payment-plan-v33.print', $id))->assertOk()
                ->assertSee('<tr data-approved-settings-version><th>'.__('bank_payment.basis_settings_version', [], $locale).'</th><td>1</td></tr>', false)
                ->assertSee(__('bank_payment.request_signatures', [], $locale))
                ->assertSee(__('bank_payment.settlement_signatures', [], $locale))
                ->assertSee(__('bank_payment.manual_signature_note', [], $locale))
                ->assertSee('data-signature-slot="request_director" data-workflow-recorded="true"', false)
                ->assertSee('data-signature-slot="finance_preparer" data-workflow-recorded="true"', false)
                ->assertSee('data-signature-slot="department_head" data-workflow-recorded="false"', false)
                ->assertSee('data-signature-slot="general_manager" data-workflow-recorded="false"', false)
                ->assertSee($approved['request']['requestApproval']['actor'])
                ->assertSee($approved['request']['requestApproval']['at'])
                ->assertSee($approved['request']['settlement']['preparedName'])
                ->assertSee($approved['request']['settlementApproval']['at'])
                ->assertDontSee('bank_payment.signature_');
        }
        $context->update(['settings' => json_encode($settings, JSON_THROW_ON_ERROR)]);
        $this->withSession(['locale' => 'id']);

        DB::table('company_coa_mappings')->where('semantic_key', 'ppl.bank.idr3')->update(['active' => false]);
        $this->actingAs($users['mk'])->postJson(route('payment-plan-v33.action'), ['id' => $id, 'version' => $version,
            'mutationId' => 'changed-mapping-maker', 'action' => 'mark_maker', 'input' => ['reference' => 'INSTRUCTION']])->assertStatus(409);
        $this->assertDatabaseCount('ppl_reservations', 0);
        DB::table('company_coa_mappings')->where('semantic_key', 'ppl.bank.idr3')->update(['active' => true]);
        $action('mk', 'mark_maker', ['reference' => 'INSTRUCTION']);
        $this->assertDatabaseHas('ppl_reservations', ['request_id' => $id, 'status' => 'active', 'amount' => '100.25']);
        $released = $action('gm', 'release_gm', ['checked' => true, 'reference' => 'RELEASE']);
        $this->get(route('payment-plan-v33.print', $id))->assertOk()
            ->assertSee('data-signature-slot="general_manager" data-workflow-recorded="true"', false)
            ->assertSee($released['request']['bankRelease']['actor'])->assertSee($released['request']['bankRelease']['at']);
        $uploaded = $upload('payment');
        $attachment = end($uploaded['request']['attachments']);
        $this->get(route('payment-plan-v33.download', $attachment['id']))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $action('fs', 'confirm_paid', ['checked' => true, 'reference' => 'ACTUAL-DEBIT', 'paidDate' => now('Asia/Jakarta')->toDateString()]);
        $this->assertDatabaseCount('journal_headers', $baselineJournals);
        $event = DB::table('ppl_payment_events')->where('request_id', $id)->sole();
        $this->assertNull($event->journal_id);
        $this->getJson(route('payment-plan-v33.data'))->assertOk()
            ->assertJsonPath('bankBalances.idr3.ledger', '500.00')
            ->assertJsonPath('bankBalances.idr3.unposted_actual_debits', '100.25')
            ->assertJsonPath('bankBalances.idr3.actual', '399.75');
        DB::table('company_coa_mappings')->where('semantic_key', 'ppl.bank.idr3')->update(['active' => false]);
        $this->assertDatabaseHas('ppl_requests', ['id' => $id, 'status' => 'paid', 'version' => $version]);
        $this->assertDatabaseCount('journal_headers', $baselineJournals);
        config(['payment_plan_v33.accounting_queue' => true]);
        $preview = ['action' => 'preview', 'id' => $id, 'version' => $version];
        $endpoint = route('payment-plan-v33.accounting-payment');
        $this->actingAs($users['fs'])->postJson($endpoint, $preview)->assertForbidden();
        $this->actingAs($users['acc'])->postJson(route('payment-plan-v33.action'), [
            'action' => 'post_external', 'id' => $id, 'version' => $version, 'mutationId' => 'direct-bypass', 'input' => [],
        ])->assertConflict()->assertJsonPath('error', 'ac_use_payment_flow');
        $this->postJson($endpoint, array_replace($preview, ['version' => $version - 1]))->assertConflict()->assertJsonPath('error', 'stale_version');
        $basis = $this->postJson($endpoint, $preview)->assertOk()->assertJsonCount(2, 'lines')->json();
        $this->assertDatabaseCount('journal_headers', $baselineJournals);
        $this->assertDatabaseHas('ppl_requests', ['id' => $id, 'status' => 'paid', 'version' => $version]);
        $post = array_replace($preview, ['action' => 'post', 'token' => $basis['token']]);
        config(['platform.period_lifecycle_preview_enabled' => true]);
        $month = substr($basis['date'], 0, 7);
        DB::table('accounting_periods')->insert(['month' => $month, 'closed' => true]);
        $this->postJson($endpoint, $post)->assertConflict()->assertJsonPath('error', 'accounting_period_closed');
        $this->postJson($endpoint, $preview)->assertConflict()->assertJsonPath('error', 'accounting_period_closed');
        $this->assertDatabaseCount('journal_headers', $baselineJournals);
        DB::table('accounting_periods')->where('month', $month)->update(['closed' => false]);
        $this->postJson($endpoint, array_replace($post, ['token' => str_repeat('0', 64)]))->assertConflict()->assertJsonPath('error', 'ac_source_changed');
        $this->actingAs($users['fs'])->postJson($endpoint, $post)->assertForbidden();
        $result = $this->actingAs($users['acc'])->postJson($endpoint, $post)->assertOk()->json();
        $this->postJson($endpoint, $post)->assertOk()->assertExactJson($result);
        $version = $result['version'];
        DB::table('company_coa_mappings')->where('semantic_key', 'ppl.bank.idr3')->update(['active' => true]);
        $this->assertSame('posted', $result['request']['status']);
        if (getenv('R1_UI_CAPTURE') && !$ap) {
            file_put_contents(getenv('R1_UI_CAPTURE').'/print.html', $this->get(route('payment-plan-v33.print', $id))->assertOk()->getContent());
            file_put_contents(getenv('R1_UI_CAPTURE').'/data.json', json_encode(['requests'=>[$result], 'bankBalances'=>[], 'apReconciliation'=>[]]));
        }
        $this->get(route('payment-plan-v33.print', $id))->assertOk()
            ->assertSee('data-bank-request-id="'.$id.'"', false)
            ->assertSee('data-bank-doc="'.$result['request']['doc'].'"', false)
            ->assertSee('111003')->assertSee('100.25')->assertSee('receipt.png')->assertSee('<img', false)->assertSee($result['request']['journal']['journalId']);
        $journal = $result['request']['journal']['journalId'];
        $this->assertSame($event->id, $result['request']['journal']['paymentEventId']);
        $this->assertDatabaseHas('ppl_payment_events', ['id' => $event->id, 'request_id' => $id, 'journal_id' => $journal]);
        $intent = DB::table('accounting_posting_intents')->where('idempotency_key', 'ppl:paid:'.$event->id)->sole();
        $this->assertSame($journal, $intent->journal_id);
        $this->assertNotNull($intent->sealed_at);
        $this->assertDatabaseHas('journal_details', ['journal_id' => $journal, 'account_code' => '111003', 'position' => 'KREDIT', 'amount' => '100.25']);
        $data = $this->getJson(route('payment-plan-v33.data'))->assertOk()
            ->assertJsonPath('bankBalances.idr3.ledger', '399.75')
            ->assertJsonPath('bankBalances.idr3.unposted_actual_debits', '0.00')
            ->assertJsonPath('bankBalances.idr3.actual', '399.75');
        $this->assertDatabaseCount('journal_headers', $baselineJournals + 1);
        $this->assertSame(2, DB::table('journal_details')->where('journal_id', $result['request']['journal']['journalId'])->count());
        if ($ap) {
            $this->assertDatabaseHas('journal_details', ['journal_id' => $result['request']['journal']['journalId'], 'account_code' => '211001', 'position' => 'DEBET', 'amount' => '100.25']);
            $this->assertDatabaseMissing('journal_details', ['journal_id' => $result['request']['journal']['journalId'], 'account_code' => '610001']);
            $this->assertSame('100.25', DB::transaction(fn () => (new \App\Modules\PaymentPlan\Services\PurchaseBillAllocation())->source($billId, $company->id))['residual']);
            $data->assertJsonPath('purchaseBills.0.residual', '100.25');
        } else {
            $this->assertDatabaseHas('journal_details', ['journal_id' => $journal, 'account_code' => $expenseCode, 'position' => 'DEBET', 'amount' => '100.25']);
        }
        $this->assertDatabaseHas('journal_details', ['position' => 'DEBET', 'amount' => '100.25']);
        $this->assertDatabaseHas('journal_details', ['position' => 'KREDIT', 'amount' => '100.25']);
        $this->get(route('payment-plan-v33.print', $id))->assertOk()
            ->assertSee($result['request']['journal']['journalId'])->assertSee('111003')->assertSee('payment.pdf')->assertDontSee('bank_payment.sourceId');
        config(['payment_plan_v33.bank_workflow' => false]);
        $this->get(route('payment-plan-v33.print', $id))->assertNotFound();
    }
}