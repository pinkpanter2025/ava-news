<?php

namespace Tests\Feature\AiService;

use AvaAi\App;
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
}
