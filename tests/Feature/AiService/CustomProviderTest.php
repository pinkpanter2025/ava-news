<?php

namespace Tests\Feature\AiService;

use AvaAi\App;
use AvaAi\Config;
use AvaAi\KeyVault;
use AvaAi\Providers\OpenAiCompatibleProvider;
use AvaAi\Providers\ProviderException;
use AvaAi\Signer;
use AvaAi\Store;
use AvaAi\UrlSafety;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** ارائه‌دهنده‌ی سفارشی سازگار با OpenAI روی سرویس مستقل: محافظ SSRF، احراز هویت، هدرها، thinking و ماندن امن تنظیم در صف */
class CustomProviderTest extends TestCase
{
    private const SECRET = 'test-shared-secret-test-shared-secret';

    private const NAME = 'custom-abcd1234';

    /** @var list<array{url: string, headers: array<string, string>, payload: array<string, mixed>}> */
    private array $sent = [];

    /** @param  array<string, string>  $env */
    private function app(array $env = []): App
    {
        $config = new Config($env + ['SHARED_SECRET' => self::SECRET, 'ALLOWED_PROVIDERS' => 'fake,custom', 'RATE_LIMIT_PER_MINUTE' => '1000', 'KEY_ENCRYPTION_SECRET' => 'encryption-secret-encryption-secret', 'INLINE_PROCESSING' => '1']);
        $app = new App($config, new Store(':memory:'));
        $app->useDnsResolver(fn (string $host): array => $host === 'internal.example.com' ? ['10.0.0.5'] : ['93.184.216.34']);
        $app->useTransport(function (string $url, array $headers, array $payload): array {
            $this->sent[] = ['url' => $url, 'headers' => $headers, 'payload' => $payload];

            return ['choices' => [['message' => ['content' => '{"ok":true}']]], 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 4]];
        });

        return $app;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function call(App $app, string $method, string $path, ?array $json = null): array
    {
        $body = $json === null ? '' : (string) json_encode($json, JSON_UNESCAPED_UNICODE);
        $headers = [];
        foreach (Signer::headers(self::SECRET, $method, $path, $body) as $name => $value) {
            $headers[strtolower($name)] = $value;
        }

        return $app->handle($method, $path, $headers, $body, '1.1.1.1');
    }

    /** @return array<string, mixed> */
    private function spec(array $override = []): array
    {
        return $override + ['base_url' => 'https://api.example.com/v1', 'auth_type' => 'bearer', 'auth_header' => null, 'extra_headers' => [], 'timeout' => 30, 'thinking' => null];
    }

    private function withKey(App $app): void
    {
        $this->assertSame(200, $this->call($app, 'PUT', '/v1/keys/'.self::NAME, ['key' => 'sk-custom-secret-key-1234'])[0]);
    }

    // ---- محافظ SSRF ----

    /** @return array<string, array{string}> */
    public static function unsafeUrls(): array
    {
        return [
            'http ساده' => ['http://api.example.com/v1'],
            'localhost' => ['https://localhost/v1'],
            'IP خصوصی' => ['https://192.168.1.10/v1'],
            'IP loopback' => ['https://127.0.0.1/v1'],
            'link-local ابری' => ['https://169.254.169.254/latest'],
            'IPv6 loopback' => ['https://[::1]/v1'],
            'نام داخلی' => ['https://db.internal/v1'],
            'بدون نقطه' => ['https://intranet/v1'],
            'نام کاربری' => ['https://user:pass@api.example.com/v1'],
            'پارامتر' => ['https://api.example.com/v1?x=1'],
            'میزبان به IP خصوصی' => ['https://internal.example.com/v1'],
            'ftp' => ['ftp://api.example.com/v1'],
        ];
    }

    #[DataProvider('unsafeUrls')]
    public function test_unsafe_base_urls_are_refused(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);

        UrlSafety::assertSafeHttpsBase($url, fn (string $host): array => $host === 'internal.example.com' ? ['10.0.0.5'] : ['93.184.216.34']);
    }

    public function test_public_https_base_url_is_accepted_and_ip_is_pinned(): void
    {
        $target = UrlSafety::assertSafeHttpsBase('https://api.example.com/v1/', fn (): array => ['93.184.216.34']);

        $this->assertSame('https://api.example.com/v1', $target['base']);
        $this->assertSame('93.184.216.34', $target['ip']);
        $this->assertSame(443, $target['port']);
    }

    public function test_host_with_any_private_address_among_many_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        UrlSafety::assertSafeHttpsBase('https://api.example.com', fn (): array => ['93.184.216.34', '10.0.0.1']);
    }

    // ---- ارائه‌دهنده ----

    public function test_bearer_auth_and_extra_headers_and_thinking_flag_are_sent(): void
    {
        $app = $this->app();
        $this->withKey($app);

        $result = $this->call($app, 'POST', '/v1/keys/'.self::NAME.'/test', ['model' => 'gpt-x', 'custom' => $this->spec(['extra_headers' => ['X-Team' => 'ava'], 'thinking' => true])]);

        $this->assertSame([200, ['ok' => true, 'tokens_in' => 3, 'tokens_out' => 4]], $result);
        $request = $this->sent[0];
        $this->assertSame('https://api.example.com/v1/chat/completions', $request['url']);
        $this->assertSame('Bearer sk-custom-secret-key-1234', $request['headers']['Authorization']);
        $this->assertSame('ava', $request['headers']['X-Team']);
        $this->assertSame(['type' => 'enabled'], $request['payload']['thinking']);
        $this->assertSame('gpt-x', $request['payload']['model']);
    }

    public function test_custom_auth_header_replaces_bearer_and_extra_header_cannot_override_auth(): void
    {
        $app = $this->app();
        $this->withKey($app);

        $this->call($app, 'POST', '/v1/keys/'.self::NAME.'/test', ['model' => 'm1', 'custom' => $this->spec(['auth_type' => 'header', 'auth_header' => 'x-api-key', 'thinking' => false])]);
        $this->assertSame('sk-custom-secret-key-1234', $this->sent[0]['headers']['x-api-key']);
        $this->assertArrayNotHasKey('Authorization', $this->sent[0]['headers']);
        $this->assertSame(['type' => 'disabled'], $this->sent[0]['payload']['thinking']);

        // هدر اضافه هم‌نام با هدر احراز هویت، کلید را عوض نمی‌کند
        $this->call($app, 'POST', '/v1/keys/'.self::NAME.'/test', ['model' => 'm1', 'custom' => $this->spec(['auth_type' => 'header', 'auth_header' => 'x-api-key', 'extra_headers' => ['x-api-key' => 'attacker']])]);
        $this->assertSame('sk-custom-secret-key-1234', $this->sent[1]['headers']['x-api-key']);
        $this->assertArrayNotHasKey('thinking', $this->sent[1]['payload'], 'thinking بدون پشتیبانی مدل فرستاده نمی‌شود');
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function badSpecs(): array
    {
        return [
            'هدر Host' => [['extra_headers' => ['Host' => 'evil.example.com']]],
            'هدر Content-Length' => [['extra_headers' => ['content-length' => '1']]],
            'تزریق خط جدید' => [['extra_headers' => ['X-A' => "ok\r\nX-Evil: 1"]]],
            'نام هدر نامعتبر' => [['extra_headers' => ['Bad Name' => 'x']]],
            'بیش از ۱۰ هدر' => [['extra_headers' => array_combine(array_map(fn (int $i): string => 'X-H'.$i, range(1, 11)), array_fill(0, 11, 'v'))]],
            'هدر احراز هویت ممنوع' => [['auth_type' => 'header', 'auth_header' => 'Host']],
            'آدرس http' => [['base_url' => 'http://api.example.com/v1']],
            'آدرس داخلی' => [['base_url' => 'https://internal.example.com/v1']],
        ];
    }

    /** @param  array<string, mixed>  $override */
    #[DataProvider('badSpecs')]
    public function test_invalid_provider_settings_never_reach_the_network(array $override): void
    {
        $app = $this->app();
        $this->withKey($app);

        [$status, $body] = $this->call($app, 'POST', '/v1/keys/'.self::NAME.'/test', ['model' => 'm1', 'custom' => $this->spec($override)]);

        $this->assertSame(200, $status);
        $this->assertFalse($body['ok']);
        $this->assertSame([], $this->sent);
    }

    public function test_key_status_lists_custom_providers_without_leaking_the_key_and_test_needs_key_and_spec(): void
    {
        $app = $this->app();

        [, $before] = $this->call($app, 'GET', '/v1/keys');
        $this->assertArrayNotHasKey(self::NAME, $before['providers']);

        $this->assertFalse($this->call($app, 'POST', '/v1/keys/'.self::NAME.'/test', ['model' => 'm1', 'custom' => $this->spec()])[1]['ok'], 'بدون کلید');
        $this->assertSame(422, $this->call($app, 'POST', '/v1/keys/'.self::NAME.'/test', ['model' => 'm1'])[0], 'بدون تنظیم اتصال');

        $this->withKey($app);
        [, $after] = $this->call($app, 'GET', '/v1/keys');

        $this->assertTrue($after['providers'][self::NAME]['configured']);
        $this->assertSame('1234', $after['providers'][self::NAME]['last4']);
        $this->assertStringNotContainsString('sk-custom-secret', json_encode($after));

        $this->assertSame(200, $this->call($app, 'DELETE', '/v1/keys/'.self::NAME)[0]);
        $this->assertArrayNotHasKey(self::NAME, $this->call($app, 'GET', '/v1/keys')[1]['providers']);
    }

    public function test_invalid_custom_name_or_disallowed_custom_is_not_found(): void
    {
        $app = $this->app();
        $this->assertSame(404, $this->call($app, 'PUT', '/v1/keys/custom-x', ['key' => 'sk-custom-secret-key-1234'])[0]);

        $denied = $this->app(['ALLOWED_PROVIDERS' => 'fake,deepseek']);
        $this->assertSame(404, $this->call($denied, 'PUT', '/v1/keys/'.self::NAME, ['key' => 'sk-custom-secret-key-1234'])[0]);
        $this->assertSame(422, $this->call($denied, 'POST', '/v1/jobs', $this->job($this->spec()))[0]);
    }

    /** @return array<string, mixed> */
    private function job(array $custom): array
    {
        return ['provider' => self::NAME, 'model' => 'm1', 'source' => ['title' => 'عنوان خبر خام برای آزمایش', 'body' => 'متن'], 'categories' => [], 'custom' => $custom];
    }

    public function test_job_with_custom_provider_runs_and_the_spec_is_stored_encrypted_not_plain(): void
    {
        $app = $this->app();
        $this->withKey($app);

        // خروجی ساختگی باید ساختار «بازنویسی» را داشته باشد
        $app->useTransport(function (string $url, array $headers, array $payload): array {
            $this->sent[] = ['url' => $url, 'headers' => $headers, 'payload' => $payload];

            return ['choices' => [['message' => ['content' => json_encode(['title' => 'تیتر', 'lead' => 'لید', 'body_html' => '<p>متن</p>', 'category_slug' => '', 'tags' => [], 'seo_title' => 'a', 'seo_description' => 'b', 'focus_keyword' => 'c', 'kicker' => ''], JSON_UNESCAPED_UNICODE)]]], 'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 6]];
        });

        [$status, $body] = $this->call($app, 'POST', '/v1/jobs', $this->job($this->spec(['extra_headers' => ['X-Secret-Team' => 'super-secret-header-value'], 'thinking' => false])));
        $this->assertSame(202, $status);

        [, $job] = $this->call($app, 'GET', '/v1/jobs/'.$body['id']);
        $this->assertSame('done', $job['status']);
        $this->assertSame(['tokens_in' => 5, 'tokens_out' => 6], $job['usage']);
        $this->assertSame('super-secret-header-value', $this->sent[0]['headers']['X-Secret-Team']);

        $stored = (string) (new \ReflectionProperty(App::class, 'store'))->getValue($app)->find($body['id'])['payload'];
        $this->assertStringNotContainsString('super-secret-header-value', $stored);
        $this->assertStringNotContainsString('api.example.com', $stored);
        $this->assertStringContainsString('custom_sealed', $stored);
    }

    public function test_job_with_unsafe_or_missing_custom_spec_is_rejected_at_submit(): void
    {
        $app = $this->app();
        $this->withKey($app);

        $this->assertSame(422, $this->call($app, 'POST', '/v1/jobs', $this->job($this->spec(['base_url' => 'https://internal.example.com/v1'])))[0]);
        $this->assertSame(422, $this->call($app, 'POST', '/v1/jobs', $this->job($this->spec(['base_url' => 'http://api.example.com/v1'])))[0]);

        $payload = $this->job([]);
        unset($payload['custom']);
        $this->assertSame(422, $this->call($app, 'POST', '/v1/jobs', $payload)[0]);
    }

    public function test_vault_seal_roundtrip_and_tamper_detection(): void
    {
        $store = new Store(':memory:');
        $vault = new KeyVault($store, new Config(['KEY_ENCRYPTION_SECRET' => 'encryption-secret-encryption-secret']));

        $sealed = $vault->seal('hello');
        $this->assertSame('hello', $vault->open($sealed));
        $this->assertNull($vault->open(substr($sealed, 0, -4).'AAAA'));
        $this->assertNull((new KeyVault($store, new Config(['KEY_ENCRYPTION_SECRET' => 'another-secret-another-secret-1'])))->open($sealed));
    }

    public function test_provider_without_key_refuses_and_name_validation(): void
    {
        $vault = new KeyVault(new Store(':memory:'), new Config(['KEY_ENCRYPTION_SECRET' => 'encryption-secret-encryption-secret']));
        $provider = new OpenAiCompatibleProvider(new Config([]), $vault, self::NAME, $this->spec(), fn (): array => ['93.184.216.34'], fn (): array => []);

        $this->assertFalse($provider->isConfigured());
        $this->expectException(ProviderException::class);
        $provider->complete('s', 'u', 'm', 16);
    }

    public function test_custom_names_are_strictly_validated(): void
    {
        $this->assertTrue(OpenAiCompatibleProvider::isCustomName('custom-abcd1234'));
        foreach (['custom-', 'custom-AB12', 'custom-ab', 'deepseek', 'custom-../x', 'custom-abcd 1234'] as $bad) {
            $this->assertFalse(OpenAiCompatibleProvider::isCustomName($bad), $bad);
        }
    }

    // ---- قالب thinking قابل تنظیم ----

    public function test_custom_thinking_template_is_merged_for_on_and_off_and_cannot_override_structural_keys(): void
    {
        $app = $this->app();
        $this->withKey($app);

        $this->call($app, 'POST', '/v1/keys/'.self::NAME.'/test', ['model' => 'm1', 'custom' => $this->spec(['thinking' => true, 'thinking_params' => ['enable_thinking' => true, 'chat_template_kwargs' => ['thinking' => true], 'model' => 'evil', 'messages' => []]])]);
        $payload = $this->sent[0]['payload'];
        $this->assertTrue($payload['enable_thinking']);
        $this->assertSame(['thinking' => true], $payload['chat_template_kwargs']);
        $this->assertSame('m1', $payload['model'], 'کلید ساختاری عوض نمی‌شود');
        $this->assertNotEmpty($payload['messages']);
        $this->assertArrayNotHasKey('thinking', $payload, 'قالب سفارشی جای پیش‌فرض را می‌گیرد');

        $this->call($app, 'POST', '/v1/keys/'.self::NAME.'/test', ['model' => 'm1', 'custom' => $this->spec(['thinking' => false, 'thinking_params' => ['enable_thinking' => false]])]);
        $this->assertFalse($this->sent[1]['payload']['enable_thinking']);
    }

    public function test_missing_or_invalid_thinking_template_falls_back_to_the_default_and_unsupported_models_get_nothing(): void
    {
        $app = $this->app();
        $this->withKey($app);

        $this->call($app, 'POST', '/v1/keys/'.self::NAME.'/test', ['model' => 'm1', 'custom' => $this->spec(['thinking' => true])]);
        $this->assertSame(['type' => 'enabled'], $this->sent[0]['payload']['thinking']);

        // فهرست (نه شیء) نامعتبر است
        $this->call($app, 'POST', '/v1/keys/'.self::NAME.'/test', ['model' => 'm1', 'custom' => $this->spec(['thinking' => false, 'thinking_params' => ['a', 'b']])]);
        $this->assertSame(['type' => 'disabled'], $this->sent[1]['payload']['thinking']);

        // قالب خیلی بزرگ
        $this->call($app, 'POST', '/v1/keys/'.self::NAME.'/test', ['model' => 'm1', 'custom' => $this->spec(['thinking' => true, 'thinking_params' => ['big' => str_repeat('x', 3000)]])]);
        $this->assertSame(['type' => 'enabled'], $this->sent[2]['payload']['thinking']);
        $this->assertArrayNotHasKey('big', $this->sent[2]['payload']);

        // مدلی که thinking ندارد: هیچ‌چیز اضافه نمی‌شود حتی اگر قالب باشد
        $this->call($app, 'POST', '/v1/keys/'.self::NAME.'/test', ['model' => 'm1', 'custom' => $this->spec(['thinking' => null, 'thinking_params' => ['enable_thinking' => true]])]);
        $this->assertArrayNotHasKey('enable_thinking', $this->sent[3]['payload']);
        $this->assertArrayNotHasKey('thinking', $this->sent[3]['payload']);
    }
}
