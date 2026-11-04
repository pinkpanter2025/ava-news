<?php

namespace Tests\Feature\AiService;

use App\Filament\Pages\AiSettings;
use App\Services\Ai\Service\AiServiceClient;
use App\Services\Ai\Service\AiServiceException;
use App\Services\SettingService;
use AvaAi\App;
use AvaAi\Config;
use AvaAi\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** مشتری سایت با سرویس واقعی (درون‌پردازشی از راه Http::fake): امضا، چرخه‌ی کار، خطاها و صفحه‌ی تنظیمات */
class AiServiceClientTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const SECRET = 'site-and-service-shared-secret-123456';

    private App $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        config(['automation.ai.url' => 'https://ai.example.org', 'automation.ai.secret' => self::SECRET]);
        $this->service = new App(new Config(['SHARED_SECRET' => self::SECRET, 'ALLOWED_PROVIDERS' => 'fake,deepseek']), new Store(':memory:'));
        $this->fakeService($this->service);
    }

    private function fakeService(App $service): void
    {
        Http::fake(function (Request $request) use ($service) {
            $headers = [];
            foreach ($request->headers() as $name => $values) {
                $headers[strtolower($name)] = (string) $values[0];
            }
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            [$status, $payload] = $service->handle($request->method(), $path, $headers, $request->body(), '10.0.0.1');

            return Http::response($payload, $status);
        });
    }

    public function test_ping_submit_fetch_and_acknowledge_round_trip(): void
    {
        $client = app(AiServiceClient::class);

        $this->assertTrue($client->isConfigured());
        $this->assertSame(['fake' => true, 'deepseek' => false], $client->ping()['providers']);

        $id = $client->submit(['provider' => 'fake', 'model' => 'fake-1', 'source' => ['title' => 'تیتر خام', 'body' => 'متن'], 'categories' => []]);
        $this->assertSame('queued', $client->fetch($id)['status']);

        $this->service->work();
        $this->assertSame('done', $client->fetch($id)['status']);

        $client->acknowledge($id);
        $this->expectException(AiServiceException::class);
        $client->fetch($id);
    }

    public function test_wrong_secret_is_reported_and_unreachable_service_gives_a_persian_error(): void
    {
        config(['automation.ai.secret' => 'another-secret-another-secret-123456']);

        try {
            app(AiServiceClient::class)->ping();
            $this->fail('امضای غلط باید رد شود');
        } catch (AiServiceException $exception) {
            $this->assertStringContainsString('کلید مشترک', $exception->getMessage());
            $this->assertStringNotContainsString('another-secret', $exception->getMessage());
        }

        config(['automation.ai.url' => '']);
        $this->expectException(AiServiceException::class);
        app(AiServiceClient::class)->ping();
    }

    public function test_connection_failure_does_not_break_the_site(): void
    {
        Http::fake(fn () => throw new ConnectionException('down'));

        $this->expectExceptionMessage('در دسترس نیست');
        app(AiServiceClient::class)->ping();
    }

    public function test_settings_page_switches_provider_and_model_and_tests_the_connection(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(AiSettings::class)
            ->assertSet('data.provider', 'fake')
            ->fillForm(['provider' => 'claude', 'model' => 'claude-haiku-5-5'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('claude', AiSettings::activeProvider());
        $this->assertSame('claude-haiku-5-5', AiSettings::activeModel('claude'));
        $this->assertSame('claude', app(SettingService::class)->get(AiSettings::PROVIDER_KEY));

        // مدل نامجاز برای ارائه‌دهنده رد می‌شود
        Livewire::test(AiSettings::class)
            ->fillForm(['provider' => 'deepseek', 'model' => 'claude-haiku-5-5'])
            ->call('save')
            ->assertHasFormErrors(['model']);

        Livewire::test(AiSettings::class)->callAction('testConnection')->assertNotified();
    }
}
