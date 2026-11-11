<?php

namespace Tests\Feature\Ai;

use App\Enums\AiJobStatus;
use App\Enums\AiJobType;
use App\Enums\RssItemStatus;
use App\Filament\Pages\AiSettings;
use App\Models\AiJob;
use App\Models\Category;
use App\Models\RssFeed;
use App\Models\RssItem;
use App\Services\Ai\AiReadiness;
use App\Services\Ai\Pipeline\AiBudget;
use App\Services\Ai\Pipeline\AiCostCalculator;
use App\Services\Dashboard\DashboardStats;
use App\Services\SettingService;
use AvaAi\App;
use AvaAi\Config;
use AvaAi\Store;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** هزینه‌ی هر کار (قیمت مدل)، سقف روزانه و توقف کارها تا روز بعد */
class AiCostTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const SECRET = 'cost-test-shared-secret-1234567890ab';

    private App $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        $this->seed(DatabaseSeeder::class);
        // ارائه‌دهنده‌ی واقعی با کلید آماده است (وگرنه خط تولید فقط «متن خام منبع» می‌سازد)؛ سرویس جعلی تست همان fake است
        $this->mock(AiReadiness::class, function (MockInterface $mock): void {
            $mock->shouldReceive('realProviderReady')->andReturn(true);
            $mock->shouldReceive('warningWithoutNetwork')->andReturn(null);
        });
        config(['automation.ai.url' => 'https://ai.example.org', 'automation.ai.secret' => self::SECRET]);
        $this->service = new App(new Config(['SHARED_SECRET' => self::SECRET, 'ALLOWED_PROVIDERS' => 'fake']), new Store(':memory:'));
        Http::fake(function (Request $request) {
            $headers = [];
            foreach ($request->headers() as $name => $values) {
                $headers[strtolower($name)] = (string) $values[0];
            }
            [$status, $payload] = $this->service->handle($request->method(), (string) parse_url($request->url(), PHP_URL_PATH), $headers, $request->body(), '10.0.0.1');

            return Http::response($payload, $status);
        });
    }

    private function rawItem(string $guid = 'g1'): RssItem
    {
        $feed = RssFeed::query()->first() ?? RssFeed::create(['title' => 'فید', 'url' => 'https://feeds.example.com/rss', 'default_category_id' => Category::query()->value('id'), 'fetch_interval_minutes' => 30, 'is_active' => true]);

        return RssItem::create(['rss_feed_id' => $feed->id, 'guid' => $guid, 'original_title' => 'تیتر خام '.$guid, 'original_body' => 'متن', 'original_url' => 'https://s.example.net/'.$guid, 'url_hash' => $guid, 'fingerprint' => $guid, 'status' => RssItemStatus::New]);
    }

    private function pipeline(): void
    {
        $this->artisan('ava:ai-pipeline')->assertSuccessful();
    }

    public function test_cost_uses_the_model_price_from_settings_then_config_defaults(): void
    {
        $calculator = app(AiCostCalculator::class);

        // پیش‌فرض config: deepseek-chat ورودی ۰٫۲۷ و خروجی ۱٫۱۰ به ازای یک میلیون
        $this->assertSame(['in' => 0.27, 'out' => 1.1], $calculator->priceOf('deepseek-chat'));
        $this->assertSame(1.37, $calculator->cost('deepseek-chat', 1_000_000, 1_000_000));
        $this->assertSame(0.0, $calculator->cost('fake-1', 5000, 5000));
        $this->assertSame(0.0, $calculator->cost('unknown-model', 5000, 5000));

        app(SettingService::class)->set('ai_prices', ['deepseek-chat' => ['in' => 2, 'out' => 4]]);
        $this->assertSame(['in' => 2.0, 'out' => 4.0], $calculator->priceOf('deepseek-chat'));
        $this->assertSame(0.003, $calculator->cost('deepseek-chat', 500, 500));
    }

    public function test_job_cost_and_tokens_are_recorded_with_the_price_of_the_models_used(): void
    {
        app(SettingService::class)->set('ai_prices', ['fake-1' => ['in' => 1000, 'out' => 2000]]);
        app(SettingService::class)->set('ai_daily_budget_usd', 100);
        $this->rawItem();

        $this->pipeline();
        $this->service->work();
        $this->pipeline();

        $job = AiJob::query()->firstOrFail();
        $this->assertSame(AiJobStatus::Completed, $job->status);
        $this->assertGreaterThan(0, $job->tokens_in);
        $this->assertEqualsWithDelta(($job->tokens_in * 1000 + $job->tokens_out * 2000) / 1_000_000, (float) $job->cost, 0.000001);
        $this->assertGreaterThan(0, (float) $job->cost);

        // قیمت بعدی کار قبلی را عوض نمی‌کند
        app(SettingService::class)->set('ai_prices', ['fake-1' => ['in' => 1, 'out' => 1]]);
        $this->assertEqualsWithDelta(($job->tokens_in * 1000 + $job->tokens_out * 2000) / 1_000_000, (float) $job->fresh()->cost, 0.000001);
    }

    public function test_budget_stops_new_jobs_until_tomorrow_then_resumes_and_warns_once(): void
    {
        app(SettingService::class)->set('ai_daily_budget_usd', 0.5);
        AiJob::create(['type' => AiJobType::Rewrite, 'status' => AiJobStatus::Completed, 'cost' => '0.6', 'tokens_in' => 1, 'tokens_out' => 1]);
        $this->rawItem();
        Log::spy();

        $this->assertTrue(app(AiBudget::class)->exhausted());
        $this->pipeline();
        $this->pipeline();

        // هیچ کار تازه‌ای فرستاده نشد و خبر خام «جدید» ماند
        $this->assertSame(1, AiJob::query()->count());
        $this->assertSame(RssItemStatus::New, RssItem::query()->firstOrFail()->status);
        Log::shouldHaveReceived('warning')->once();

        // داشبورد: کارت هزینه قرمز و پیام توقف
        $item = collect(app(DashboardStats::class)->servicesStatus())->firstWhere('key', 'ai_cost');
        $this->assertSame('error', $item['health']->value);
        $this->assertStringContainsString('متوقف', $item['summary']);

        // فردا هزینه‌ی امروز صفر است و کارها ادامه می‌یابد
        $this->travel(1)->days();
        $this->assertFalse(app(AiBudget::class)->exhausted());
        $this->pipeline();
        $this->assertSame(2, AiJob::query()->count());
    }

    public function test_results_of_jobs_already_sent_are_still_collected_when_the_budget_is_exhausted(): void
    {
        app(SettingService::class)->set('ai_daily_budget_usd', 100);
        $this->rawItem();
        $this->pipeline();
        $this->service->work();

        app(SettingService::class)->set('ai_daily_budget_usd', 0);
        $this->pipeline();

        $this->assertSame(AiJobStatus::Completed, AiJob::query()->firstOrFail()->status);
    }

    public function test_settings_page_saves_the_price_of_the_selected_model_and_switches_prices_with_the_model(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(AiSettings::class)
            ->assertSet('data.price_in', 0)
            ->fillForm(['provider' => 'deepseek', 'model' => 'deepseek-chat', 'price_in' => '0.5', 'price_out' => '1.5'])
            ->call('save')
            ->assertHasNoFormErrors();

        $prices = app(SettingService::class)->get('ai_prices');
        $this->assertEquals(['in' => 0.5, 'out' => 1.5], $prices['deepseek-chat']);

        Livewire::test(AiSettings::class)->assertSet('data.price_in', 0.5)->assertSet('data.price_out', 1.5);

        // قیمت منفی رد می‌شود
        Livewire::test(AiSettings::class)->fillForm(['price_in' => '-1'])->call('save')->assertHasFormErrors(['price_in']);
    }
}
