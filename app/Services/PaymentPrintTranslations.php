<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class PaymentPrintTranslations
{
    private const LANGUAGES = ['id' => 'id', 'en' => 'en', 'zh_CN' => 'zh'];

    private const OFFICE_PROXY = 'socks5h://mgi-translation-vpn.railway.internal:1055';

    private const TAILNET_HOST_PATTERN = '(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.){2}ts\.net';

    public function __construct(private readonly LibreTranslateService $libreTranslate) {}

    /**
     * Translate descriptions whose source language was not stored. Return only
     * successful translations so the caller can keep its existing fallback.
     */
    public function forDisplay(iterable $originals, int $companyId = 0): array
    {
        $locale = app()->getLocale();
        if (!config('payment_plan_erp.translation.display_enabled') || !isset(self::LANGUAGES[$locale])) {
            return [];
        }

        $target = $locale === 'zh_CN'
            ? (string) config('payment_plan_erp.translation.chinese_target', 'zh')
            : self::LANGUAGES[$locale];
        $keys = [];
        foreach ($originals as $original) {
            // Keep embedded links usable and never send them to the translator.
            if (!is_string($original) || !preg_match('/\p{L}/u', $original) || mb_strlen($original) > 5000
                || preg_match('~(?:https?://|www\.)~i', $original)) {
                continue;
            }
            $keys[$original] = 'erp-display-lang:'.hash('sha256', json_encode([
                $companyId, $target, config('payment_plan_erp.translation.office_url'),
                config('payment_plan_erp.translation.url'), config('libretranslate.version'), $original,
            ], JSON_THROW_ON_ERROR));
        }
        if ($keys === []) {
            return [];
        }

        $translations = [];
        $cached = Cache::many(array_values($keys));
        $pending = [];
        foreach ($keys as $original => $key) {
            if (is_string($cached[$key] ?? null)) {
                $translations[$original] = $cached[$key];
            } elseif (count($pending) < 50) {
                $pending[] = (string) $original;
            }
        }
        if ($pending === []) {
            return $translations;
        }

        try {
            [$url, $options, $timeout, $credentials] = $this->connection();
            $results = Http::pool(function (Pool $pool) use ($pending, $target, $url, $options, $timeout, $credentials) {
                foreach ($pending as $index => $original) {
                    // LibreTranslate detects one source language per request, even for a batch.
                    $pool->as((string) $index)->withOptions($options)
                        ->connectTimeout(2)->timeout($timeout)->withoutRedirecting()->post($url.'/translate', [
                            'q' => $original, 'source' => 'auto', 'target' => $target, 'format' => 'text',
                        ] + $credentials);
                }
            }, concurrency: count($pending));
        } catch (ConnectionException | RuntimeException) {
            return $translations;
        }

        foreach ($pending as $index => $original) {
            $response = $results[$index] ?? null;
            $value = $response instanceof Response && $response->successful() ? $response->json('translatedText') : null;
            if (is_string($value) && trim($value) !== '') {
                $translations[$original] = trim($value);
                Cache::put($keys[$original], $translations[$original], now()->addDays(7));
            }
        }

        return $translations;
    }

    public function forPrint(array $payment, int $companyId, string $source = 'id'): array
    {
        $source = array_key_exists($source, self::LANGUAGES) ? $source : 'id';
        $fields = [];
        foreach (['department', 'subject', 'purpose'] as $key) {
            $fields[$key] = $this->text($payment[$key] ?? null);
        }
        foreach ($payment['settlement']['lines'] ?? $payment['lines'] ?? [] as $i => $line) {
            $fields['line-'.$i] = $this->text($line['description'] ?? null);
        }
        $fields = array_filter($fields, static fn ($text) => $text !== '');
        $texts = array_values(array_unique($fields));
        $targetCodes = self::LANGUAGES;
        $targetCodes['zh_CN'] = (string) config('payment_plan_erp.translation.chinese_target', 'zh');

        $translated = array_fill_keys($texts, []);
        foreach ($texts as $text) {
            $translated[$text][$source] = $text;
        }

        if ($texts !== [] && config('payment_plan_erp.translation.enabled')) {
            try {
                $this->fill($texts, $companyId, $source, $targetCodes, $translated);
            } catch (ConnectionException | RuntimeException) {
                // Preserve the original and any cached language if the private service is unavailable.
            }
        }

        $rows = array_map(static fn ($text) => $translated[$text], $fields);
        $complete = $rows !== [] && !array_filter($rows, static fn ($row) => count($row) !== count(self::LANGUAGES));

        return ['source' => $source, 'fields' => $rows, 'complete' => $complete];
    }

    private function text(mixed $value): string
    {
        return implode("\n", array_values(array_unique(array_filter(array_map(
            static fn ($item) => is_string($item) ? trim($item) : '',
            is_array($value) ? $value : [$value],
        )))));
    }

    private function fill(array $texts, int $company, string $source, array $codes, array &$translated): void
    {
        $pending = [];
        $keys = [];
        $remaining = 5000;
        $languages = array_diff(array_keys($codes), [$source]);
        foreach ($texts as $text) {
            $length = mb_strlen($text);
            foreach ($languages as $locale) {
                $keys[$locale][$text] = 'ppl-print-lang:'.hash('sha256', json_encode([
                    $company, $codes[$source], $codes[$locale],
                    config('payment_plan_erp.translation.office_url') ?: config('payment_plan_erp.translation.url'),
                    config('libretranslate.version'), $text,
                ], JSON_THROW_ON_ERROR));
            }
            if ($length <= $remaining) {
                $pending[] = $text;
                $remaining -= $length;
            }
        }
        $tasks = [];
        foreach ($keys as $locale => $byText) {
            $cached = Cache::many(array_values($byText));
            foreach ($byText as $text => $key) {
                if (is_string($cached[$key] ?? null) && $cached[$key] !== '') {
                    $translated[$text][$locale] = $cached[$key];
                }
            }
            $tasks[$locale] = array_values(array_filter($pending, static fn ($text) => !isset($translated[$text][$locale])));
        }
        $tasks = array_filter($tasks);
        if ($tasks === []) {
            return;
        }

        [$url, $options, $timeout, $credentials] = $this->connection();
        $results = Http::pool(function (Pool $pool) use ($tasks, $codes, $source, $url, $options, $timeout, $credentials) {
            $requests = [];
            foreach ($tasks as $locale => $missing) {
                $requests[] = $pool->as($locale)->withOptions($options)
                    ->connectTimeout(2)->timeout($timeout)->withoutRedirecting()->post($url.'/translate', [
                        'q' => $missing, 'source' => $codes[$source], 'target' => $codes[$locale], 'format' => 'text',
                    ] + $credentials);
            }

            return $requests;
        });

        foreach ($tasks as $locale => $missing) {
            $response = $results[$locale] ?? null;
            if (!$response instanceof Response || !$response->successful()) {
                continue;
            }
            $values = $response->json('translatedText');
            if (!is_array($values) || !array_is_list($values) || count($values) !== count($missing)) {
                continue;
            }
            foreach ($missing as $i => $text) {
                $value = is_string($values[$i]) ? trim($values[$i]) : '';
                if ($value !== '') {
                    Cache::put($keys[$locale][$text], $value, now()->addDays(7));
                    $translated[$text][$locale] = $value;
                }
            }
        }
    }

    private function connection(): array
    {
        $officeUrl = (string) config('payment_plan_erp.translation.office_url');
        if ($officeUrl !== '') {
            $officeUrl = rtrim($officeUrl, '/');
            $key = (string) config('payment_plan_erp.translation.office_api_key');
            $host = self::TAILNET_HOST_PATTERN;
            $https = preg_match("~\Ahttps://$host\z~i", $officeUrl);
            $http = $key !== '' && preg_match("~\Ahttp://$host:8443\z~i", $officeUrl);
            if (!extension_loaded('curl') || (!$https && !$http)) {
                throw new RuntimeException('Office translation requires cURL and an authorized Tailscale device URL.');
            }

            // Resolve the device name inside the tailnet and never bypass the private proxy.
            return [$officeUrl, [
                'proxy' => self::OFFICE_PROXY,
                'verify' => true,
                'curl' => [CURLOPT_NOPROXY => ''],
            ], 20, $key !== '' ? ['api_key' => $key] : []];
        }

        $url = (string) config('payment_plan_erp.translation.url');
        if ($url === '') {
            return [$this->libreTranslate->endpoint(), ['proxy' => ''], 8, []];
        }
        if ($url !== 'http://mgi-libretranslate.railway.internal:5000') {
            throw new RuntimeException('Payment Plan requires the dedicated private LibreTranslate endpoint.');
        }

        return [$url, ['proxy' => ''], 8, []];
    }
}
