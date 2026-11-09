<?php

namespace Tests\Feature\Security;

use App\Support\AdminPanelPath;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** هدرهای امنیتی، کوکی امن در production و proxy مورد اعتماد از env */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Cache::flush();
    }

    public function test_site_pages_get_a_strict_nonce_based_csp_and_basic_headers(): void
    {
        $response = $this->get('/')->assertOk();
        $csp = (string) $response->headers->get('Content-Security-Policy');

        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-[A-Za-z0-9]+'/", $csp);
        $this->assertStringNotContainsString("'unsafe-eval'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        $this->assertStringContainsString("base-uri 'self'", $csp);
        $response->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->assertStringContainsString('camera=()', (string) $response->headers->get('Permissions-Policy'));

        // اسکریپت تم داخل صفحه همان nonce هدر را دارد
        preg_match("/'nonce-([A-Za-z0-9]+)'/", $csp, $match);
        $this->assertStringContainsString('<script nonce="'.$match[1].'">', (string) $response->getContent());
    }

    public function test_cached_pages_get_the_fresh_nonce_of_each_request(): void
    {
        $this->get('/')->assertHeader('X-Page-Cache', 'MISS');
        $second = $this->get('/')->assertHeader('X-Page-Cache', 'HIT');

        preg_match("/'nonce-([A-Za-z0-9]+)'/", (string) $second->headers->get('Content-Security-Policy'), $match);
        $this->assertStringContainsString('<script nonce="'.$match[1].'">', (string) $second->getContent());
    }

    public function test_admin_panel_gets_its_own_policy_and_404s_get_headers_too(): void
    {
        $login = $this->get('/'.trim((string) AdminPanelPath::resolve(), '/').'/login')->assertOk();
        $csp = (string) $login->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("'unsafe-eval'", $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);

        $this->get('/no-such-page-at-all')->assertNotFound()->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_hsts_only_in_production_over_https(): void
    {
        $this->get('/')->assertHeaderMissing('Strict-Transport-Security');

        config(['security.hsts' => true]);
        $this->get('https://localhost/')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        $this->get('http://localhost/')->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_session_cookie_is_secure_httponly_and_samesite_by_default_in_production(): void
    {
        // همان عبارت config/session.php با APP_ENV=production
        $config = (function (): array {
            $env = $_ENV['APP_ENV'] ?? null;
            $_ENV['APP_ENV'] = 'production';
            putenv('APP_ENV=production');
            $values = require config_path('session.php');
            $env === null ? putenv('APP_ENV') : putenv('APP_ENV='.$env);
            $_ENV['APP_ENV'] = $env;

            return $values;
        })();

        $this->assertTrue((bool) $config['secure']);
        $this->assertTrue((bool) $config['http_only']);
        $this->assertSame('lax', $config['same_site']);
    }

    public function test_forwarded_ip_is_used_only_from_trusted_proxies(): void
    {
        Route::get('/__ip', fn (Request $request) => $request->ip());

        // بدون TRUSTED_PROXIES هدر جعلی اثر ندارد
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->withHeader('X-Forwarded-For', '5.5.5.5')->get('/__ip')->assertSee('10.0.0.1');

        config(['security.trusted_proxies' => '10.0.0.1']);
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->withHeader('X-Forwarded-For', '5.5.5.5')->get('/__ip')->assertSee('5.5.5.5');
        // از IP ناشناس، باز هم جعلی پذیرفته نمی‌شود
        $this->withServerVariables(['REMOTE_ADDR' => '7.7.7.7'])->withHeader('X-Forwarded-For', '5.5.5.5')->get('/__ip')->assertSee('7.7.7.7');
    }
}
