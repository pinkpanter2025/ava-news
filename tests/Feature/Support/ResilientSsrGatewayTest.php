<?php

namespace Tests\Feature\Support;

use App\Support\Inertia\ResilientSsrGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Ssr\Gateway;
use Tests\TestCase;

/**
 * قطع‌کن مدار SSR: بعد از یک خطای اتصال، تا ۳۰ ثانیه دیگر سراغ سرور node نمی‌رود (صفحه بی‌معطلی سمت مرورگر ساخته می‌شود).
 */
class ResilientSsrGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['inertia.ssr.enabled' => true, 'inertia.ssr.ensure_bundle_exists' => false]);
    }

    public function test_gateway_is_bound_to_the_resilient_one(): void
    {
        $this->assertInstanceOf(ResilientSsrGateway::class, app(Gateway::class));
    }

    public function test_connection_failure_skips_ssr_for_thirty_seconds(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            throw new ConnectionException('refused');
        });
        $gateway = app(Gateway::class);

        $this->assertNull($gateway->dispatch(['component' => 'home'], request()));
        $this->assertNull($gateway->dispatch(['component' => 'home'], request()));
        $this->assertSame(1, $calls);

        // بعد از ۳۰ ثانیه دوباره امتحان می‌شود
        $this->travel(31)->seconds();
        $gateway->dispatch(['component' => 'home'], request());
        $this->assertSame(2, $calls);
    }

    public function test_healthy_ssr_server_still_renders(): void
    {
        Http::fake(['*' => Http::response(['head' => ['<title>t</title>'], 'body' => '<div>ok</div>'])]);

        $response = app(Gateway::class)->dispatch(['component' => 'home'], request());

        $this->assertSame('<div>ok</div>', $response?->body);
    }

    public function test_noindex_pages_skip_ssr(): void
    {
        Http::fake(['*' => Http::response(['head' => [], 'body' => '<div>ok</div>'])]);
        $gateway = app(Gateway::class);

        $this->assertNull($gateway->dispatch(['component' => 'search'], Request::create('/search?q=x')));
        $this->assertNull($gateway->dispatch(['component' => 'search'], Request::create('/en/search')));
        $this->get('/search?q=x')->assertHeader('X-Robots-Tag', 'noindex, follow');
        $this->assertNotNull($gateway->dispatch(['component' => 'home'], Request::create('/news/1/x')));
        Http::assertSentCount(1);
    }
}
