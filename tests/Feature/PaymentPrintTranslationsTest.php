<?php

namespace Tests\Feature;

use App\Services\PaymentPrintTranslations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentPrintTranslationsTest extends TestCase
{
    private const URL = 'http://mgi-libretranslate.railway.internal:5000';

    public function test_translations_batch_only_descriptions_and_reuse_results_for_the_same_company(): void
    {
        config([
            'cache.default' => 'array',
            'payment_plan_erp.translation.enabled' => true,
            'payment_plan_erp.translation.url' => self::URL,
        ]);
        Http::fake([
            self::URL.'/translate' => fn (Request $request) => Http::response([
                'translatedText' => match ($request['target']) {
                    'en' => ['Finance', 'Office internet', 'Monthly service'],
                    'zh' => ['财务部', '办公室网络', '月度服务'],
                },
            ]),
        ]);
        Http::preventStrayRequests();

        $payment = [
            'department' => 'Keuangan',
            'subject' => 'Internet kantor',
            'purpose' => ['Internet kantor', 'Internet kantor'],
            'doc' => 'DOC-PRIVATE',
            'vendor' => 'VENDOR-PRIVATE',
            'settlement' => ['lines' => [['description' => 'Layanan bulanan', 'total' => '175.00']]],
        ];
        $service = app(PaymentPrintTranslations::class);
        $result = $service->forPrint($payment, 1);

        $this->assertTrue($result['complete']);
        $this->assertSame(['id' => 'Internet kantor', 'en' => 'Office internet', 'zh_CN' => '办公室网络'], $result['fields']['subject']);
        $this->assertSame($result['fields']['subject'], $result['fields']['purpose']);
        $this->assertSame('月度服务', $result['fields']['line-0']['zh_CN']);
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('id', $request['source']);
            $this->assertSame(['Keuangan', 'Internet kantor', 'Layanan bulanan'], $request['q']);
            $this->assertArrayNotHasKey('api_key', $request->data());
        }
        $this->assertSame($result, $service->forPrint($payment, 1));
        Http::assertSentCount(2);
        $this->assertSame($result, $service->forPrint($payment, 2));
        Http::assertSentCount(4);
    }

    public function test_retains_chinese_original_and_retries_only_the_missing_language(): void
    {
        config([
            'cache.default' => 'array',
            'payment_plan_erp.translation.enabled' => true,
            'payment_plan_erp.translation.url' => self::URL,
        ]);
        $indonesianAttempts = 0;
        Http::fake(function (Request $request) use (&$indonesianAttempts) {
            $this->assertSame('zh', $request['source']);
            $this->assertSame(['办公室网络'], $request['q']);

            return match ($request['target']) {
                'en' => Http::response(['translatedText' => ['Office internet']]),
                'id' => ++$indonesianAttempts === 1
                    ? Http::response([], 503)
                    : Http::response(['translatedText' => ['Internet kantor']]),
            };
        });

        $service = app(PaymentPrintTranslations::class);
        $payment = ['subject' => '办公室网络'];
        $partial = $service->forPrint($payment, 1, 'zh_CN');
        $this->assertFalse($partial['complete']);
        $this->assertSame(['zh_CN' => '办公室网络', 'en' => 'Office internet'], $partial['fields']['subject']);
        $this->assertTrue($service->forPrint($payment, 1, 'zh_CN')['complete']);
        Http::assertSentCount(3);
    }

    public function test_rejects_public_endpoints_and_preserves_the_original(): void
    {
        config([
            'payment_plan_erp.translation.enabled' => true,
            'payment_plan_erp.translation.url' => 'https://translations.example.com',
        ]);
        Http::fake();
        $result = app(PaymentPrintTranslations::class)->forPrint(['subject' => 'Office internet'], 1, 'en');

        $this->assertSame(['source' => 'en', 'fields' => ['subject' => ['en' => 'Office internet']], 'complete' => false], $result);
        Http::assertNothingSent();
    }

    public function test_office_translations_use_verified_https_through_the_private_proxy(): void
    {
        $url = 'https://finance-test.tail1234.ts.net';
        config([
            'cache.default' => 'array',
            'payment_plan_erp.translation.enabled' => true,
            'payment_plan_erp.translation.url' => self::URL,
            'payment_plan_erp.translation.office_url' => $url,
        ]);
        Http::fake(function (Request $request, array $options) use ($url) {
            $this->assertSame($url.'/translate', $request->url());
            $this->assertSame('socks5h://mgi-translation-vpn.railway.internal:1055', $options['proxy']);
            $this->assertTrue($options['verify']);
            $this->assertFalse($options['allow_redirects']);
            $this->assertSame('', $options['curl'][CURLOPT_NOPROXY]);

            return Http::response(['translatedText' => [$request['target'] === 'en' ? 'Subscription' : '订阅']]);
        });

        $result = app(PaymentPrintTranslations::class)->forPrint(['subject' => 'Langganan'], 1);

        $this->assertTrue($result['complete']);
        $this->assertSame('订阅', $result['fields']['subject']['zh_CN']);
        Http::assertSentCount(2);
    }

    public function test_office_configuration_errors_do_not_fall_back_to_other_endpoints(): void
    {
        config([
            'payment_plan_erp.translation.enabled' => true,
            'payment_plan_erp.translation.url' => self::URL,
        ]);
        Http::fake();
        $service = app(PaymentPrintTranslations::class);
        foreach ([
            'http://finance-test.tail1234.ts.net',
            'http://finance-test.tail1234.ts.net:8443',
            'https://finance-test.tail1234.ts.net.example.org',
            'https://finance-test.tail1234.ts.net:5000',
            'https://finance-test.tail1234.ts.net/translate',
        ] as $url) {
            config(['payment_plan_erp.translation.office_url' => $url]);

            $result = $service->forPrint(['subject' => 'Langganan'], 1);

            $this->assertFalse($result['complete']);
            $this->assertSame(['id' => 'Langganan'], $result['fields']['subject']);
        }
        Http::assertNothingSent();
    }

    public function test_office_http_uses_the_authenticated_tailnet_only_port_and_server_language_codes(): void
    {
        $url = 'http://finance-test.tail1234.ts.net:8443';
        config([
            'cache.default' => 'array',
            'payment_plan_erp.translation.enabled' => true,
            'payment_plan_erp.translation.office_url' => $url,
            'payment_plan_erp.translation.office_api_key' => 'fixture-key',
            'payment_plan_erp.translation.chinese_target' => 'zh-Hans',
        ]);
        Http::fake(function (Request $request, array $options) use ($url) {
            $this->assertSame($url.'/translate', $request->url());
            $this->assertSame('fixture-key', $request['api_key']);
            $this->assertSame('zh-Hans', $request['source']);
            $this->assertSame('socks5h://mgi-translation-vpn.railway.internal:1055', $options['proxy']);
            $this->assertSame('', $options['curl'][CURLOPT_NOPROXY]);
            $this->assertFalse($options['allow_redirects']);
            $this->assertSame(20, $options['timeout']);

            return Http::response(['translatedText' => [$request['target'] === 'en' ? 'Subscription' : 'Langganan']]);
        });

        $result = app(PaymentPrintTranslations::class)->forPrint(['subject' => '订阅'], 1, 'zh_CN');

        $this->assertTrue($result['complete']);
        $this->assertSame('Langganan', $result['fields']['subject']['id']);
        Http::assertSentCount(2);
    }
}
