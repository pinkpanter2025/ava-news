<?php

namespace Tests\Feature\Support;

use App\Support\Net\SafeHttpClient;
use App\Support\Net\UnsafeUrlException;
use App\Support\Net\UrlGuard;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** محافظ SSRF و کلاینت امن HTTP */
class UrlGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        UrlGuard::resolveUsing(fn (string $host): array => match ($host) {
            'public.example.com' => ['93.184.216.34'],
            'ipv6.example.com' => ['2606:2800:220:1:248:1893:25c8:1946'],
            'mixed.example.com' => ['93.184.216.34', '192.168.1.10'],
            'metadata.example.com' => ['169.254.169.254'],
            'loop.example.com' => ['127.0.0.1'],
            'mapped.example.com' => ['::ffff:10.0.0.1'],
            'ula.example.com' => ['fd00::1'],
            'cgnat.example.com' => ['100.64.1.1'],
            default => [],
        });
    }

    protected function tearDown(): void
    {
        UrlGuard::resolveUsing(null);

        parent::tearDown();
    }

    public function test_public_urls_are_accepted_and_return_the_checked_ip(): void
    {
        $target = UrlGuard::assertPublicHttpUrl('https://public.example.com/feed.xml');

        $this->assertSame(['scheme' => 'https', 'host' => 'public.example.com', 'port' => 443, 'ip' => '93.184.216.34'], $target);
        $this->assertSame(80, UrlGuard::assertPublicHttpUrl('http://public.example.com/a')['port']);
        $this->assertSame('2606:2800:220:1:248:1893:25c8:1946', UrlGuard::assertPublicHttpUrl('https://ipv6.example.com/')['ip']);
        $this->assertSame('8.8.8.8', UrlGuard::assertPublicHttpUrl('http://8.8.8.8/')['ip']);
    }

    /** @return array<string, array{string}> */
    public static function unsafeUrls(): array
    {
        return [
            'localhost' => ['http://localhost/'],
            'localhost subdomain' => ['http://app.localhost/'],
            'loopback v4' => ['http://127.0.0.1/'],
            'loopback v4 other' => ['http://127.1.2.3/'],
            'loopback v6' => ['http://[::1]/'],
            'private 10' => ['http://10.0.0.1/'],
            'private 172' => ['http://172.16.5.4/'],
            'private 192' => ['http://192.168.0.1/'],
            'metadata' => ['http://169.254.169.254/latest/meta-data'],
            'unspecified' => ['http://0.0.0.0/'],
            'cgnat' => ['http://100.64.0.1/'],
            'multicast' => ['http://224.0.0.1/'],
            'ula v6' => ['http://[fd00::1]/'],
            'link local v6' => ['http://[fe80::1]/'],
            'mapped v6 private' => ['http://[::ffff:192.168.1.1]/'],
            'dotless host' => ['http://intranet/'],
            'internal suffix' => ['http://printer.local/'],
            'internal suffix 2' => ['http://db.internal/'],
            'ftp' => ['ftp://public.example.com/'],
            'file' => ['file:///etc/passwd'],
            'gopher' => ['gopher://public.example.com/'],
            'javascript' => ['javascript:alert(1)'],
            'credentials' => ['http://user:pass@public.example.com/'],
            'odd port' => ['http://public.example.com:6379/'],
            'port 8080' => ['http://public.example.com:8080/'],
            'newline' => ["http://public.example.com/\r\nHost: evil"],
            'space' => ['http://public.example.com/ x'],
            'empty' => [''],
            'no host' => ['http:///path'],
            'unresolvable' => ['http://nonexistent.example.com/'],
            'mixed dns answers' => ['http://mixed.example.com/'],
            'dns to metadata' => ['http://metadata.example.com/'],
            'dns to loopback' => ['http://loop.example.com/'],
            'dns to mapped private' => ['http://mapped.example.com/'],
            'dns to ula' => ['http://ula.example.com/'],
            'dns to cgnat' => ['http://cgnat.example.com/'],
        ];
    }

    #[DataProvider('unsafeUrls')]
    public function test_unsafe_urls_are_rejected(string $url): void
    {
        $this->expectException(UnsafeUrlException::class);

        UrlGuard::assertPublicHttpUrl($url);
    }

    public function test_safe_client_returns_the_body(): void
    {
        Http::fake(['https://public.example.com/*' => Http::response('<rss/>', 200)]);

        $result = SafeHttpClient::get('https://public.example.com/feed');

        $this->assertSame(200, $result['status']);
        $this->assertSame('<rss/>', $result['body']);
    }

    public function test_safe_client_follows_public_redirects_but_blocks_internal_ones(): void
    {
        Http::fake([
            'https://public.example.com/a' => Http::response('', 302, ['Location' => '/b']),
            'https://public.example.com/b' => Http::response('ok', 200),
            'https://public.example.com/evil' => Http::response('', 302, ['Location' => 'http://127.0.0.1/admin']),
            'https://public.example.com/meta' => Http::response('', 301, ['Location' => 'http://metadata.example.com/']),
        ]);

        $this->assertSame('ok', SafeHttpClient::get('https://public.example.com/a')['body']);

        foreach (['https://public.example.com/evil', 'https://public.example.com/meta'] as $url) {
            try {
                SafeHttpClient::get($url);
                $this->fail('ریدایرکت به آدرس داخلی باید رد شود.');
            } catch (UnsafeUrlException) {
                $this->addToAssertionCount(1);
            }
        }

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '127.0.0.1') || str_contains($request->url(), 'metadata'));
    }

    public function test_safe_client_limits_redirect_count_and_body_size(): void
    {
        Http::fake([
            'https://public.example.com/loop' => Http::response('', 302, ['Location' => '/loop']),
            'https://public.example.com/big' => Http::response(str_repeat('x', SafeHttpClient::MAX_BYTES + 1), 200),
        ]);

        foreach (['https://public.example.com/loop' => 'ریدایرکت', 'https://public.example.com/big' => 'حجم'] as $url => $word) {
            try {
                SafeHttpClient::get($url);
                $this->fail('باید رد شود.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString($word, $exception->getMessage());
            }
        }
    }
}
