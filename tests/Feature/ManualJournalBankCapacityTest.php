<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\PaymentPlan\Services\ErpBankBalance;
use App\Modules\Platform\Models\Company;
use App\Support\PostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

class ManualJournalBankCapacityTest extends \Tests\TestCase
{
    use RefreshDatabase;

    private function fixture(string $bankAmount = '500.00'): array
    {
        config(['payment_plan_v33.bank_workflow' => true, 'payment_plan_v33.erp_bank_balance' => true]);
        $actor = User::factory()->create(['role' => 'FINANCE']);
        $company = Company::create(['code' => 'MGI', 'name' => 'Synthetic', 'active' => true, 'base_currency' => 'IDR']);
        foreach (['111003', '310001', '610001'] as $code) DB::table('accounts')->insert(['account_code' => $code,
            'account_name' => 'Synthetic', 'normal_balance' => 'DEBET', 'coa_type' => 'Other', 'report_pos' => 'NERACA']);
        DB::table('company_coa_mappings')->insert(['company_id' => $company->id, 'semantic_key' => 'ppl.bank.idr3', 'account_code' => '111003', 'active' => true]);
        $settings = ['erp_cutoff' => '2026-01-01', 'accounts' => [['id' => 'idr3', 'currency' => 'IDR']]];
        DB::table('ppl_financial_contexts')->insert(['company_id' => $company->id, 'settings' => json_encode($settings)]);
        $request = (string) \Illuminate\Support\Str::uuid();
        DB::table('ppl_requests')->insert(['id' => $request, 'company_id' => $company->id, 'owner_user_id' => $actor->id,
            'doc' => 'HELD-IDR3', 'status' => 'bank_maker', 'payload' => '{}']);
        DB::table('ppl_reservations')->insert(['request_id' => $request, 'company_id' => $company->id,
            'account_key' => 'idr3', 'currency' => 'IDR', 'amount' => '400.00', 'status' => 'active']);
        PostingService::post(['transaction_date' => '2026-01-01'], [
            ['account_code' => '111003', 'position' => 'DEBET', 'amount' => $bankAmount],
            ['account_code' => '310001', 'position' => 'KREDIT', 'amount' => $bankAmount]]);
        $this->actingAs($actor);
        return compact('company', 'settings');
    }

    private function state(array $f): array
    {
        $state = [];
        foreach (['journal_headers', 'journal_details', 'accounting_posting_intents', 'ppl_reservations', 'ppl_payment_events', 'assets'] as $table) {
            $state[$table] = DB::table($table)->get()->toJson();
        }
        $state['balance'] = app(ErpBankBalance::class)->project($f['company']->id, ['id' => 'idr3', 'currency' => 'IDR'], $f['settings']);
        return $state;
    }

    public function test_fx_bank_capacity_uses_final_rounded_idr_amount(): void
    {
        $f = $this->fixture();
        $this->seedFx(auth()->id());
        $payload = static fn (string $part, string $total) => ['transaction_date' => '2026-01-03',
            'description' => 'Synthetic FX bank credit', 'currency_code' => 'USD', 'details' => [
                ['account_code' => '610001', 'position' => 'DEBET', 'amount_txn' => $part],
                ['account_code' => '610001', 'position' => 'DEBET', 'amount_txn' => $part],
                ['account_code' => '111003', 'position' => 'KREDIT', 'amount_txn' => $total],
            ]];
        $before = $this->state($f);
        $blocked = $this->post(route('jurnal.store'), $payload('2.00', '4.00'));
        if ($path = getenv('FX_BANK_RED_EVIDENCE')) {
            file_put_contents($path, json_encode(['status' => $blocked->status(), 'success' => session('success'),
                'balance' => $this->state($f)['balance'], 'bank_credit' => DB::table('journal_details')->where('account_code', '111003')->where('position', 'KREDIT')->value('amount')], JSON_THROW_ON_ERROR));
        }
        $blocked->assertSessionHasErrors(['currency_code' => 'funds_insufficient']);
        $this->assertSame($before, $this->state($f));
        $this->post(route('jurnal.store'), $payload('1.00', '2.00'))->assertSessionHas('success');
        $this->assertDatabaseHas('journal_details', ['account_code' => '111003', 'position' => 'KREDIT', 'amount' => '100.00']);
        $this->assertSame('0.00', $this->state($f)['balance']['available']);
    }

    protected function seedFx(int $actor): void
    {
        config(['platform.multicurrency_enabled' => true]);
        $this->seed(\Database\Seeders\CurrencySeeder::class);
        app(\App\Modules\Currency\Services\ExchangeRateService::class)->save([
            'currency_code' => 'USD', 'rate' => '49.998', 'rate_date' => '2026-01-03', 'type' => 'SPOT', 'source' => 'BI',
        ], null, $actor);
    }

    public function test_bank_credit_date_switches_at_jakarta_midnight_and_does_not_require_erp_projection(): void
    {
        $this->fixture();
        $payload = ['transaction_date' => '2026-11-28', 'description' => 'Synthetic Jakarta boundary', 'details' => [
            ['account_code' => '610001', 'position' => 'DEBET', 'amount' => '100.00'],
            ['account_code' => '111003', 'position' => 'KREDIT', 'amount' => '100.00'],
        ]];
        config(['payment_plan_v33.erp_bank_balance' => false]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-27 16:59:59 UTC'));
        try {
            $this->assertSame('2026-11-27', ErpBankBalance::businessDate());
            $this->post(route('jurnal.store'), $payload)->assertSessionHas('error',
                fn ($error) => str_contains($error, 'future_protected_bank_credit'));
            $this->assertDatabaseCount('journal_headers', 1);

            $nonBank = $payload;
            $nonBank['details'][1]['account_code'] = '310001';
            $this->post(route('jurnal.store'), $nonBank)->assertSessionHas('success');

            config(['payment_plan_v33.erp_bank_balance' => true]);
            $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-27 17:00:00 UTC'));
            $this->assertSame('2026-11-28', ErpBankBalance::businessDate());
            $this->post(route('jurnal.store'), $payload)->assertSessionHas('success');
            $this->assertDatabaseHas('journal_details', ['account_code' => '111003', 'position' => 'KREDIT', 'amount' => '100.00']);
        } finally {
            $this->travelBack();
        }
    }

    public function test_manual_journal_cannot_spend_reserved_idr3_and_affordable_write_preserves_hold(): void
    {
        $f = $this->fixture();
        $before = $this->state($f);
        $this->assertSame('100.00', $before['balance']['available']);
        $payload = ['transaction_date' => '2026-01-03', 'description' => 'Manual reserved bank capacity probe', 'details' => [
            ['account_code' => '610001', 'position' => 'DEBET', 'amount' => '200.00'],
            ['account_code' => '111003', 'position' => 'KREDIT', 'amount' => '200.00']]];
        $response = $this->post(route('jurnal.store'), $payload);
        $after = $this->state($f);
        if ($path = getenv('MANUAL_WRITER_EVIDENCE')) file_put_contents($path, json_encode([
            'before' => $before['balance'], 'after' => $after['balance'], 'unchanged' => $before === $after,
            'http_status' => $response->status(), 'journals_before' => count(json_decode($before['journal_headers'])),
            'journals_after' => count(json_decode($after['journal_headers']))], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND);
        $response->assertSessionHas('error');
        $this->assertEquals($before, $after);
        foreach ($payload['details'] as &$line) $line['amount'] = '100.00';
        unset($line);
        $this->post(route('jurnal.store'), $payload)->assertSessionHas('success');
        $balance = $this->state($f)['balance'];
        $this->assertSame('400.00', $balance['actual']);
        $this->assertSame('400.00', $balance['reserved']);
        $this->assertSame('0.00', $balance['available']);
        $this->assertDatabaseCount('journal_headers', 2);
    }

    public function test_deleting_bank_receipts_cannot_spend_reserved_idr3(): void
    {
        $f = $this->fixture('200.00');
        $addReceipt = static fn (string $amount) => PostingService::post([
            'transaction_date' => '2026-01-02',
            'journal_type' => 'MANUAL',
        ], [
            ['account_code' => '111003', 'position' => 'DEBET', 'amount' => $amount],
            ['account_code' => '310001', 'position' => 'KREDIT', 'amount' => $amount],
        ]);
        $large = $addReceipt('200.00');
        $small = $addReceipt('100.00');
        $before = $this->state($f);

        $this->assertSame('100.00', $before['balance']['available']);
        $this->delete(route('jurnal.destroy', [$large->getKey()]))->assertSessionHas('error');
        $this->assertSame($before, $this->state($f));

        $this->delete(route('jurnal.destroy', [$small->getKey()]))->assertSessionHas('success');
        $after = $this->state($f);
        $this->assertSame('400.00', $after['balance']['actual']);
        $this->assertSame('400.00', $after['balance']['reserved']);
        $this->assertSame('0.00', $after['balance']['available']);
        $this->assertSame($before['ppl_reservations'], $after['ppl_reservations']);
        $this->assertDatabaseHas('journal_headers', ['journal_id' => $large->getKey()]);
        $this->assertDatabaseMissing('journal_headers', ['journal_id' => $small->getKey()]);
    }

    public function test_edit_uses_net_current_bank_impact_and_preserves_held_funds(): void
    {
        $f = $this->fixture('300.00');
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-18 18:30:00', 'UTC'));
        try {
            $receipt = PostingService::post(['transaction_date' => '2026-11-19', 'journal_type' => 'MANUAL'], [
                ['account_code' => '111003', 'position' => 'DEBET', 'amount' => '200.00'],
                ['account_code' => '310001', 'position' => 'KREDIT', 'amount' => '200.00'],
            ]);
            $url = route('jurnal.update', [$receipt->getKey()]);
            $payload = ['transaction_date' => '2026-11-19', 'description' => 'Adjusted receipt', 'details' => [
                ['account_code' => '111003', 'position' => 'DEBET', 'amount' => '200.00'],
                ['account_code' => '310001', 'position' => 'KREDIT', 'amount' => '200.00'],
            ]];
            $before = $this->state($f);
            $this->assertSame('100.00', $before['balance']['available']);
            $future = array_replace($payload, ['transaction_date' => '2026-11-20']);
            $other = $payload;
            $other['details'][0]['account_code'] = '610001';
            foreach ([$future, $other] as $invalid) {
                $this->put($url, $invalid)->assertSessionHas('error', fn ($error) => str_contains($error, 'funds_insufficient'));
                $this->assertSame($before, $this->state($f));
            }
            $payload['details'][0]['amount'] = $payload['details'][1]['amount'] = '100.00';
            $this->put($url, $payload)->assertSessionHas('success');
            $after = $this->state($f);
            $this->assertSame('400.00', $after['balance']['actual']);
            $this->assertSame('0.00', $after['balance']['available']);
            $this->assertSame($before['ppl_reservations'], $after['ppl_reservations']);
        } finally {
            $this->travelBack();
        }
    }

    public function test_bulk_delete_checks_combined_current_bank_impact(): void
    {
        $f = $this->fixture('300.00');
        $ids = [];
        foreach (['2026-01-02', '2026-01-03', '2099-01-01'] as $date) {
            $ids[] = PostingService::post(['transaction_date' => $date, 'journal_type' => 'MANUAL'], [
                ['account_code' => '111003', 'position' => 'DEBET', 'amount' => '100.00'],
                ['account_code' => '310001', 'position' => 'KREDIT', 'amount' => '100.00'],
            ])->getKey();
        }
        $before = $this->state($f);
        $this->assertSame('100.00', $before['balance']['available']);
        $this->delete(route('jurnal.massDestroy'), ['ids' => $ids])->assertSessionHas('error');
        $this->assertSame($before, $this->state($f));
        $this->delete(route('jurnal.massDestroy'), ['ids' => [$ids[0], $ids[2]]])->assertSessionHas('success');
        $after = $this->state($f);
        $this->assertSame('400.00', $after['balance']['actual']);
        $this->assertSame('0.00', $after['balance']['available']);
        $this->assertSame($before['ppl_reservations'], $after['ppl_reservations']);
        $this->assertDatabaseCount('journal_headers', 2);
    }

    public static function importFormats(): array
    {
        return [['csv'], ['xlsx']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('importFormats')]
    public function test_reimport_cannot_remove_reserved_bank_capacity(string $format): void
    {
        $f = $this->fixture('300.00');
        PostingService::post(['transaction_date' => '2026-01-02', 'source_doc_no' => 'GJ-R1-REIMPORT', 'journal_type' => 'MANUAL'], [
            ['account_code' => '111003', 'position' => 'DEBET', 'amount' => '200.00'],
            ['account_code' => '310001', 'position' => 'KREDIT', 'amount' => '200.00'],
        ]);
        $before = $this->state($f);
        $this->assertSame('100.00', $before['balance']['available']);
        $csv = "Tanggal,No Jurnal,No Bukti,Deskripsi,Col5,Col6,Nilai Debet,Nilai Kredit,Akun\n"
            ."2026-01-02,GJ-R1-REIMPORT,TEST,Reclassify,,,200.00,0.00,610001\n"
            ."2026-01-02,GJ-R1-REIMPORT,TEST,Reclassify,,,0.00,200.00,310001\n";
        $upload = static function (string $content) use ($format) {
            if ($format === 'csv') return \Illuminate\Http\UploadedFile::fake()->createWithContent('r1.csv', $content);
            $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $book->getActiveSheet()->fromArray(array_map('str_getcsv', explode("\n", trim($content))));
            ob_start();
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save('php://output');
            return \Illuminate\Http\UploadedFile::fake()->createWithContent('r1.xlsx', ob_get_clean());
        };
        $this->post(route('jurnal.import'), ['file_excel' => $upload($csv)])
            ->assertSessionHas('error', fn ($error) => str_contains($error, 'funds_insufficient'));
        $this->assertSame($before, $this->state($f));
        $affordable = str_replace(['200.00', '610001'], ['100.00', '111003'], $csv);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->post(route('jurnal.import'), ['file_excel' => $upload($affordable)])->assertSessionHas('success');
            $state = $this->state($f);
            $this->assertSame('0.00', $state['balance']['available']);
            $this->assertSame($before['ppl_reservations'], $state['ppl_reservations']);
            $this->assertDatabaseCount('journal_headers', 2);
        }
    }

    public function test_opening_replacement_checks_future_day_and_retains_hold(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-27 12:00:00', 'Asia/Jakarta'));
        try {
            $f = $this->fixture();
            DB::table('accounts')->where('account_code', '310001')->update(['normal_balance' => 'KREDIT']);
            $day = '2026-11-28';
            $url = route('account.store_opening_balance');
            $import = route('account.import_opening_balance');
            $replace = fn (string $bank) => $this->post($url, ['transaction_date' => $day,
                'balances' => ['111003' => $bank, '610001' => bcsub('100.01', $bank, 2), '310001' => '100.01']]);
            $replace('100.01')->assertSessionHas('success');
            // Witness older committed GL from before future protected credits were blocked.
            $old = PostingService::post(['transaction_date' => $day, 'journal_type' => 'MANUAL'], [
                ['account_code' => '610001', 'position' => 'DEBET', 'amount' => '100.01'],
                ['account_code' => '111003', 'position' => 'KREDIT', 'amount' => '100.01'],
            ]);
            $before = $this->state($f);
            $this->assertSame('100.00', $before['balance']['available']);
            $replace('0.00')->assertSessionHas('error', fn ($error) => str_contains($error, 'funds_insufficient'));
            $this->assertSame($before, $this->state($f));
            $this->post($import, ['tanggal_saldo' => $day, 'file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('opening.csv',
                "Account,Name,Debit,Credit\n610001,Other,100.01,0\n310001,Equity,0,100.01\n")])
                ->assertSessionHas('error', fn ($error) => str_contains($error, 'funds_insufficient'));
            $this->assertSame($before, $this->state($f));
            $replace('0.01')->assertSessionHas('success');
            $projection = new ErpBankBalance();
            $this->assertSame('0.00', $projection->minimumAvailableSince('111003', '100.00', $day));
            $this->post(route('jurnal.store'), ['transaction_date' => $day, 'description' => 'Synthetic replacement funding', 'details' => [
                ['account_code' => '111003', 'position' => 'DEBET', 'amount' => '0.01'],
                ['account_code' => '310001', 'position' => 'KREDIT', 'amount' => '0.01'],
            ]])->assertSessionHas('success');
            $replace('0.00')->assertSessionHas('success');
            $this->assertSame('0.00', $projection->minimumAvailableSince('111003', '100.00', $day));
            $this->assertSame($before['ppl_reservations'], $this->state($f)['ppl_reservations']);
            $this->assertDatabaseHas('journal_details', ['journal_id' => $old->getKey(), 'account_code' => '111003', 'position' => 'KREDIT', 'amount' => '100.01']);
        } finally {
            $this->travelBack();
        }
    }

    public function test_opening_balance_replacement_must_preserve_reserved_idr3(): void
    {
        $f = $this->fixture('300.00');
        DB::table('accounts')->where('account_code', '310001')->update(['normal_balance' => 'KREDIT']);
        $url = route('account.store_opening_balance');
        $payload = ['transaction_date' => '2026-01-02', 'balances' => ['111003' => '200.00', '310001' => '200.00']];
        $this->post($url, $payload)->assertSessionHas('success');
        $before = $this->state($f);
        $this->assertSame('100.00', $before['balance']['available']);
        $this->post($url, ['transaction_date' => $payload['transaction_date'], 'balances' => ['111003' => '0', '310001' => '0']])
            ->assertSessionHas('error', fn ($error) => str_contains($error, 'funds_insufficient'));
        $this->assertSame($before, $this->state($f));
        $import = route('account.import_opening_balance');
        $csv = static fn ($amount) => \Illuminate\Http\UploadedFile::fake()->createWithContent('opening.csv',
            "Account,Name,Debit,Credit\n610001,Other,$amount,0\n310001,Equity,0,$amount\n");
        $this->post($import, ['tanggal_saldo' => $payload['transaction_date'], 'file' => $csv('200.00')])
            ->assertSessionHas('error', fn ($error) => str_contains($error, 'funds_insufficient'));
        $this->assertSame($before, $this->state($f));
        $payload['balances'] = ['111003' => '100.00', '310001' => '100.00'];
        $this->post($url, $payload)->assertSessionHas('success');
        $this->assertSame('0.00', $this->state($f)['balance']['available']);
    }
}
