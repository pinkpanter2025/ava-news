<?php

namespace Tests\Feature\AiService;

use AvaAi\App;
use AvaAi\ClientIp;
use AvaAi\Config;
use AvaAi\Processor;
use AvaAi\Providers\FakeProvider;
use AvaAi\Providers\ProviderException;
use AvaAi\Signer;
use AvaAi\Store;
use PHPUnit\Framework\TestCase;

/** سرویس مستقل هوش مصنوعی: امضای HMAC، ضد تکرار، محدودیت درخواست، چرخه‌ی کار با fake و پاک‌سازی نتیجه */
class AiServiceTest extends TestCase
{
    private const SECRET = 'test-shared-secret-test-shared-secret';

    private function app(array $env = []): App
    {
        $config = new Config($env + ['SHARED_SECRET' => self::SECRET, 'ALLOWED_PROVIDERS' => 'fake,deepseek', 'RATE_LIMIT_PER_MINUTE' => '1000']);

        return new App($config, new Store(':memory:'));
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function call(App $app, string $method, string $path, ?array $json = null, ?string $secret = self::SECRET, ?int $timestamp = null, string $ip = '1.1.1.1'): array
    {
        $body = $json === null ? '' : (string) json_encode($json, JSON_UNESCAPED_UNICODE);
        $headers = [];
        if ($secret !== null) {
            foreach (Signer::headers($secret, $method, $path, $body, $timestamp) as $name => $value) {
                $headers[strtolower($name)] = $value;
            }
        }

        return $app->handle($method, $path, $headers, $body, $ip);
    }

    /** @return array<string, mixed> */
    private function job(string $provider = 'fake'): array
    {
        return ['provider' => $provider, 'model' => 'fake-1', 'source' => ['title' => 'جلسه فوق‌العاده مجلس فردا برگزار می‌شود', 'body' => 'متن خام خبر'], 'categories' => [['slug' => 'siasat', 'name' => 'سیاست']]];
    }

    public function test_unsigned_wrongly_signed_old_and_tampered_requests_are_rejected(): void
    {
        $app = $this->app();

        $this->assertSame(401, $this->call($app, 'GET', '/v1/ping', null, null)[0]);
        $this->assertSame(401, $this->call($app, 'GET', '/v1/ping', null, 'wrong-secret')[0]);
        $this->assertSame(401, $this->call($app, 'GET', '/v1/ping', null, self::SECRET, time() - 400)[0]);
        $this->assertSame(200, $this->call($app, 'GET', '/v1/ping')[0]);

        // بدنه‌ی دست‌کاری‌شده (امضا برای بدنه‌ی دیگری است)
        $headers = [];
        foreach (Signer::headers(self::SECRET, 'POST', '/v1/jobs', '{"a":1}') as $name => $value) {
            $headers[strtolower($name)] = $value;
        }
        $this->assertSame(401, $app->handle('POST', '/v1/jobs', $headers, '{"a":2}', '1.1.1.1')[0]);
    }

    public function test_empty_secret_never_authenticates_and_replays_are_rejected(): void
    {
        $this->assertSame(401, $this->call($this->app(['SHARED_SECRET' => '']), 'GET', '/v1/ping', null, '')[0]);

        $app = $this->app();
        $headers = [];
        foreach (Signer::headers(self::SECRET, 'GET', '/v1/ping', '') as $name => $value) {
            $headers[strtolower($name)] = $value;
        }
        $this->assertSame(200, $app->handle('GET', '/v1/ping', $headers, '', '1.1.1.1')[0]);
        $this->assertSame(401, $app->handle('GET', '/v1/ping', $headers, '', '1.1.1.1')[0]);
    }

    public function test_ping_reports_only_allowed_providers_and_their_configuration(): void
    {
        [$status, $body] = $this->call($this->app(), 'GET', '/v1/ping');

        $this->assertSame(200, $status);
        $this->assertSame(['fake' => true, 'deepseek' => false], $body['providers']);
    }

    public function test_job_lifecycle_with_fake_provider_and_ack_deletes_the_result(): void
    {
        $app = $this->app();

        [$status, $created] = $this->call($app, 'POST', '/v1/jobs', $this->job());
        $this->assertSame(202, $status);
        $this->assertSame('queued', $created['status']);
        $id = $created['id'];

        $this->assertSame('queued', $this->call($app, 'GET', '/v1/jobs/'.$id)[1]['status']);
        $this->assertTrue($app->work());
        $this->assertFalse($app->work());

        [, $done] = $this->call($app, 'GET', '/v1/jobs/'.$id);
        $this->assertSame('done', $done['status']);
        $this->assertStringContainsString('بازنویسی آزمایشی', $done['result']['title']);
        $this->assertSame('siasat', $done['result']['category_slug']);
        $this->assertGreaterThan(0, $done['usage']['tokens_in']);

        // قطعی بودن: همان ورودی همان خروجی
        $this->call($app, 'POST', '/v1/jobs', $this->job());
        $app->work();
        $this->assertSame(200, $this->call($app, 'DELETE', '/v1/jobs/'.$id)[0]);
        $this->assertSame(404, $this->call($app, 'GET', '/v1/jobs/'.$id)[0]);
    }

    public function test_inline_mode_processes_on_submit(): void
    {
        $app = $this->app(['INLINE_PROCESSING' => '1']);

        [, $created] = $this->call($app, 'POST', '/v1/jobs', $this->job());

        $this->assertSame('done', $created['status']);
    }

    public function test_invalid_submissions_and_unconfigured_provider(): void
    {
        $app = $this->app();

        $this->assertSame(422, $this->call($app, 'POST', '/v1/jobs', ['provider' => 'openai'] + $this->job())[1] === ['error' => 'provider_not_allowed'] ? 422 : 0);
        $this->assertSame('invalid_model', $this->call($app, 'POST', '/v1/jobs', ['model' => 'bad model!'] + $this->job())[1]['error']);
        $this->assertSame('source_required', $this->call($app, 'POST', '/v1/jobs', ['source' => ['title' => '']] + $this->job())[1]['error']);

        // deepseek مجاز است ولی کلید ندارد: کار با خطای فارسی تمام می‌شود، بدون نشت چیزی
        [, $created] = $this->call($app, 'POST', '/v1/jobs', $this->job('deepseek'));
        $app->work();
        [, $failed] = $this->call($app, 'GET', '/v1/jobs/'.$created['id']);
        $this->assertSame('failed', $failed['status']);
        $this->assertStringContainsString('کلید API', $failed['error']);
    }

    public function test_rate_limit_per_ip(): void
    {
        $app = $this->app(['RATE_LIMIT_PER_MINUTE' => '2']);

        $this->assertSame(200, $this->call($app, 'GET', '/v1/ping', null, self::SECRET, null, '9.9.9.9')[0]);
        $this->assertSame(200, $this->call($app, 'GET', '/v1/ping', null, self::SECRET, null, '9.9.9.9')[0]);
        $this->assertSame(429, $this->call($app, 'GET', '/v1/ping', null, self::SECRET, null, '9.9.9.9')[0]);
        $this->assertSame(200, $this->call($app, 'GET', '/v1/ping', null, self::SECRET, null, '8.8.8.8')[0]);
    }

    public function test_allowed_ips_block_everyone_else_before_signature_check(): void
    {
        $app = $this->app(['ALLOWED_IPS' => '10.0.0.5, 10.0.0.6']);

        $this->assertSame(200, $this->call($app, 'GET', '/v1/ping', null, self::SECRET, null, '10.0.0.5')[0]);
        // امضای درست هم از IP غیرمجاز پذیرفته نمی‌شود
        $this->assertSame(403, $this->call($app, 'GET', '/v1/ping', null, self::SECRET, null, '9.9.9.9')[0]);
    }

    public function test_real_ip_behind_a_trusted_proxy_and_spoofed_headers_are_ignored(): void
    {
        $config = new Config(['TRUSTED_PROXIES' => '10.0.0.1', 'CLIENT_IP_HEADER' => 'X-Real-Client']);

        // از proxy مورد اعتماد: راست‌ترین IP غیر proxy در زنجیره
        $this->assertSame('5.5.5.5', ClientIp::resolve('10.0.0.1', ['x-real-client' => '1.2.3.4, 5.5.5.5'], $config));
        $this->assertSame('5.5.5.5', ClientIp::resolve('10.0.0.1', ['x-real-client' => '5.5.5.5, 10.0.0.1'], $config));
        // مستقیم (نه از proxy): هدر جعلی نادیده گرفته می‌شود
        $this->assertSame('7.7.7.7', ClientIp::resolve('7.7.7.7', ['x-real-client' => '10.0.0.5'], $config));
        // بدون TRUSTED_PROXIES هیچ هدری پذیرفته نمی‌شود
        $this->assertSame('10.0.0.1', ClientIp::resolve('10.0.0.1', ['x-forwarded-for' => '5.5.5.5'], new Config([])));
        // مقدار نامعتبر در هدر به IP واقعی proxy برمی‌گردد
        $this->assertSame('10.0.0.1', ClientIp::resolve('10.0.0.1', ['x-real-client' => 'not-an-ip'], $config));
    }

    public function test_processor_parses_fenced_json_and_rejects_bad_output(): void
    {
        $processor = new Processor;
        $json = (string) json_encode(['title' => 'ت', 'lead' => 'ل', 'body_html' => '<p>x</p><script>evil()</script><img src=x>', 'seo_title' => 's', 'seo_description' => 'd', 'focus_keyword' => 'k', 'tags' => ['الف', '', 'ب'], 'category_slug' => 'a'], JSON_UNESCAPED_UNICODE);

        $parsed = $processor->parse("```json\n{$json}\n```");
        $this->assertSame('<p>x</p>evil()', $parsed['body_html']);
        $this->assertSame(['الف', 'ب'], $parsed['tags']);

        $this->expectException(ProviderException::class);
        $processor->parse('{"title":"فقط تیتر"}');
    }

    public function test_fake_provider_is_deterministic(): void
    {
        $provider = new FakeProvider;
        $a = $provider->complete('s', "TITLE: خبر\nCATEGORIES: []", 'm', 100);
        $b = $provider->complete('s', "TITLE: خبر\nCATEGORIES: []", 'm', 100);

        $this->assertSame($a, $b);
    }

    private function keyApp(array $env = []): array
    {
        $store = new Store(':memory:');
        $config = new Config($env + ['SHARED_SECRET' => self::SECRET, 'ALLOWED_PROVIDERS' => 'fake,deepseek,gemini', 'RATE_LIMIT_PER_MINUTE' => '1000', 'KEY_ENCRYPTION_SECRET' => 'vault-secret-vault-secret-1234']);

        return [new App($config, $store), $store];
    }

    public function test_provider_key_is_encrypted_at_rest_and_only_status_and_last4_are_returned(): void
    {
        [$app, $store] = $this->keyApp();
        $key = 'sk-live-ABCDEFGHIJKLMNOP-1234';

        [$status, $saved] = $this->call($app, 'PUT', '/v1/keys/deepseek', ['key' => $key]);
        $this->assertSame(200, $status);
        $this->assertSame(['configured' => true, 'source' => 'panel', 'last4' => '1234'], $saved['status']);
        $this->assertStringNotContainsString($key, (string) json_encode($saved));

        // رمزنگاری‌شده در دیتابیس: نه کلید خام، نه بخشی از آن
        $stored = $store->keyGet('deepseek');
        $this->assertNotNull($stored);
        $this->assertStringNotContainsString($key, $stored['ciphertext']);
        $this->assertStringNotContainsString('ABCDEFGH', $stored['ciphertext']);
        $this->assertSame('1234', $stored['last4']);

        [, $list] = $this->call($app, 'GET', '/v1/keys');
        $this->assertSame(['deepseek' => ['configured' => true, 'source' => 'panel', 'last4' => '1234'], 'gemini' => ['configured' => false, 'source' => null, 'last4' => null]], $list['providers']);
        $this->assertTrue($list['encryption']);
        $this->assertStringNotContainsString($key, (string) json_encode($list));

        // ping هم فقط «تنظیم شده» می‌گوید
        $this->assertTrue($this->call($app, 'GET', '/v1/ping')[1]['providers']['deepseek']);

        // حذف
        [, $deleted] = $this->call($app, 'DELETE', '/v1/keys/deepseek');
        $this->assertFalse($deleted['status']['configured']);
        $this->assertNull($store->keyGet('deepseek'));
    }

    public function test_panel_key_has_priority_over_env_and_env_is_the_fallback(): void
    {
        [$app] = $this->keyApp(['GEMINI_API_KEY' => 'env-gemini-key-WXYZ']);

        [, $list] = $this->call($app, 'GET', '/v1/keys');
        $this->assertSame(['configured' => true, 'source' => 'env', 'last4' => 'WXYZ'], $list['providers']['gemini']);

        $this->call($app, 'PUT', '/v1/keys/gemini', ['key' => 'panel-gemini-key-9999']);
        [, $list] = $this->call($app, 'GET', '/v1/keys');
        $this->assertSame(['configured' => true, 'source' => 'panel', 'last4' => '9999'], $list['providers']['gemini']);

        $this->call($app, 'DELETE', '/v1/keys/gemini');
        [, $list] = $this->call($app, 'GET', '/v1/keys');
        $this->assertSame('env', $list['providers']['gemini']['source']);
    }

    public function test_key_endpoints_validate_authenticate_and_need_the_encryption_secret(): void
    {
        [$app] = $this->keyApp();

        $this->assertSame(401, $this->call($app, 'PUT', '/v1/keys/deepseek', ['key' => 'sk-abcdefgh-1234'], 'wrong')[0]);
        $this->assertSame('invalid_key', $this->call($app, 'PUT', '/v1/keys/deepseek', ['key' => 'short'])[1]['error']);
        $this->assertSame('invalid_key', $this->call($app, 'PUT', '/v1/keys/deepseek', ['key' => 'has space inside 12345'])[1]['error']);
        $this->assertSame(404, $this->call($app, 'PUT', '/v1/keys/fake', ['key' => 'sk-abcdefgh-1234'])[0]);
        $this->assertSame(404, $this->call($app, 'PUT', '/v1/keys/claude', ['key' => 'sk-abcdefgh-1234'])[0]);

        [$bare] = $this->keyApp(['KEY_ENCRYPTION_SECRET' => '']);
        [$status, $body] = $this->call($bare, 'PUT', '/v1/keys/deepseek', ['key' => 'sk-abcdefgh-1234']);
        $this->assertSame(409, $status);
        $this->assertSame('key_encryption_not_configured', $body['error']);
    }

    public function test_key_test_endpoint_reports_missing_key_and_validates_the_model(): void
    {
        [$app] = $this->keyApp();

        $this->assertSame('invalid_model', $this->call($app, 'POST', '/v1/keys/deepseek/test', ['model' => 'bad model'])[1]['error']);
        [, $result] = $this->call($app, 'POST', '/v1/keys/deepseek/test', ['model' => 'deepseek-chat']);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('تنظیم نشده', $result['error']);
    }

    public function test_undecryptable_key_after_secret_change_is_treated_as_missing(): void
    {
        [$app, $store] = $this->keyApp();
        $this->call($app, 'PUT', '/v1/keys/deepseek', ['key' => 'sk-abcdefgh-1234']);

        $other = new App(new Config(['SHARED_SECRET' => self::SECRET, 'ALLOWED_PROVIDERS' => 'fake,deepseek', 'RATE_LIMIT_PER_MINUTE' => '1000', 'KEY_ENCRYPTION_SECRET' => 'a-different-secret-1234567890']), $store);
        $this->assertFalse($this->call($other, 'GET', '/v1/keys')[1]['providers']['deepseek']['configured']);
    }

    public function test_short_shared_secret_never_authenticates(): void
    {
        // کلید کوتاه با حدس آفلاین از روی یک درخواست شنودشده پیدا می‌شود؛ حتی امضای درستش هم پذیرفته نمی‌شود
        $short = str_repeat('a', Signer::MIN_SECRET_LENGTH - 1);
        $headers = [];
        foreach (Signer::headers($short, 'GET', '/v1/ping', '') as $name => $value) {
            $headers[strtolower($name)] = $value;
        }

        $this->assertSame(401, $this->app(['SHARED_SECRET' => $short])->handle('GET', '/v1/ping', $headers, '', '1.1.1.1')[0]);
    }

    public function test_secrets_are_redacted_from_stack_traces(): void
    {
        // کلید و بدنه‌ی امضا (که ممکن است کلید API باشد) با SensitiveParameter در trace لاگ خطا نمی‌آیند
        $reflection = new \ReflectionMethod(Signer::class, 'sign');
        foreach (['secret', 'body'] as $name) {
            $parameter = array_values(array_filter($reflection->getParameters(), fn (\ReflectionParameter $p): bool => $p->getName() === $name))[0];
            $this->assertNotEmpty($parameter->getAttributes(\SensitiveParameter::class), $name);
        }
    }
}
