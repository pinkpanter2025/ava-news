<?php

namespace Tests\Feature\Ai;

use App\Filament\Pages\AiSettings;
use App\Services\Ai\Service\AiServiceClient;
use AvaAi\App;
use AvaAi\Config;
use AvaAi\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** کلید API از پنل: فقط با درخواست امضاشده به سرویس، رمزنگاری در سرویس، بدون ذخیره یا لاگ در سایت */
class AiKeysPanelTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const SECRET = 'keys-panel-shared-secret-1234567890';

    private const KEY = 'sk-panel-SUPERSECRET-key-7788';

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        RateLimiter::clear('ai-key-test:1');
        config(['automation.ai.url' => 'https://ai.example.org', 'automation.ai.secret' => self::SECRET]);
        $this->store = new Store(':memory:');
        $service = new App(new Config(['SHARED_SECRET' => self::SECRET, 'ALLOWED_PROVIDERS' => 'fake,deepseek,gemini,claude', 'KEY_ENCRYPTION_SECRET' => 'panel-vault-secret-1234567890']), $this->store);
        $this->bridge(fn (Request $request): array => $service->handle($request->method(), (string) parse_url($request->url(), PHP_URL_PATH), $this->headers($request), $request->body(), '10.0.0.1'));
    }

    /** @return array<string, string> */
    private function headers(Request $request): array
    {
        $headers = [];
        foreach ($request->headers() as $name => $values) {
            $headers[strtolower($name)] = (string) $values[0];
        }

        return $headers;
    }

    private function bridge(callable $handler): void
    {
        app()->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
        Http::fake(function (Request $request) use ($handler) {
            [$status, $payload] = $handler($request);

            return Http::response($payload, $status);
        });
    }

    private function page(): Testable
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        return Livewire::test(AiSettings::class);
    }

    public function test_status_shows_not_configured_then_configured_with_last_four_digits_only(): void
    {
        $page = $this->page();
        $page->assertSee('تنظیم نشده');

        $page->callFormComponentAction('keys_deepseek', 'setKey_deepseek', ['api_key' => self::KEY])->assertHasNoFormComponentActionErrors();

        $this->assertSame(['configured' => true, 'source' => 'panel', 'last4' => '7788'], $page->get('keyStatuses')['deepseek']);
        $page->assertSee('••••7788')->assertDontSee(self::KEY)->assertDontSee('SUPERSECRET');
        // روی سرویس رمزنگاری‌شده است
        $stored = $this->store->keyGet('deepseek');
        $this->assertNotNull($stored);
        $this->assertStringNotContainsString('SUPERSECRET', $stored['ciphertext']);
    }

    public function test_the_key_is_never_stored_or_logged_in_the_main_site(): void
    {
        $page = $this->page();
        $page->callFormComponentAction('keys_gemini', 'setKey_gemini', ['api_key' => self::KEY]);

        foreach (DB::select('SHOW TABLES') as $row) {
            $table = (string) array_values((array) $row)[0];
            $dump = json_encode(DB::table($table)->get());
            $this->assertStringNotContainsString('SUPERSECRET', (string) $dump, "کلید در جدول {$table} ذخیره شده است");
        }
        $this->assertDatabaseHas('activity_log', ['log_name' => 'ai', 'event' => 'key_saved']);

        $logFile = storage_path('logs/laravel.log');
        $this->assertStringNotContainsString('SUPERSECRET', is_file($logFile) ? (string) file_get_contents($logFile) : '');
    }

    public function test_delete_and_connection_test_actions(): void
    {
        $page = $this->page();
        $page->callFormComponentAction('keys_claude', 'setKey_claude', ['api_key' => self::KEY]);
        $this->assertSame('panel', $page->get('keyStatuses')['claude']['source']);

        $page->callFormComponentAction('keys_claude', 'deleteKey_claude');
        $this->assertFalse($page->get('keyStatuses')['claude']['configured']);
        $this->assertNull($this->store->keyGet('claude'));
        $this->assertDatabaseHas('activity_log', ['log_name' => 'ai', 'event' => 'key_deleted']);
    }

    public function test_invalid_key_and_missing_encryption_secret_give_persian_errors_and_nothing_is_saved(): void
    {
        $page = $this->page();

        $page->callFormComponentAction('keys_deepseek', 'setKey_deepseek', ['api_key' => 'short'])->assertHasFormComponentActionErrors(['api_key']);
        $this->assertNull($this->store->keyGet('deepseek'));

        $bare = new App(new Config(['SHARED_SECRET' => self::SECRET, 'ALLOWED_PROVIDERS' => 'fake,deepseek']), new Store(':memory:'));
        $this->bridge(fn (Request $request): array => $bare->handle($request->method(), (string) parse_url($request->url(), PHP_URL_PATH), $this->headers($request), $request->body(), '10.0.0.1'));
        $page->callFormComponentAction('keys_deepseek', 'setKey_deepseek', ['api_key' => self::KEY])->assertNotified('کلید ثبت نشد');
    }

    public function test_page_still_opens_when_the_service_is_down(): void
    {
        $this->bridge(fn () => throw new ConnectionException('down'));

        $this->page()->assertSee('سرویس هوش مصنوعی در دسترس نیست')->assertSee('نامشخص');
    }

    public function test_only_super_admin_sees_keys_and_the_client_reports_status_without_keys(): void
    {
        foreach (['chief_editor', 'editor', 'reporter'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin')->get(AiSettings::getUrl())->assertForbidden();
        }

        app(AiServiceClient::class)->saveKey('deepseek', self::KEY);
        $this->assertStringNotContainsString('SUPERSECRET', (string) json_encode(app(AiServiceClient::class)->keys()));
    }
}
