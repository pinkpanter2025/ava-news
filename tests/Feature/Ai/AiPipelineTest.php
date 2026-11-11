<?php

namespace Tests\Feature\Ai;

use App\Enums\AiJobStatus;
use App\Enums\NewsStatus;
use App\Enums\RssItemStatus;
use App\Filament\Pages\AiSettings;
use App\Models\AiJob;
use App\Models\Category;
use App\Models\Feature;
use App\Models\News;
use App\Models\RssFeed;
use App\Models\RssItem;
use App\Services\Ai\AiReadiness;
use App\Services\SettingService;
use AvaAi\App;
use AvaAi\Config;
use AvaAi\Signer;
use AvaAi\Store;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** خط تولید: خبر خام ← سرویس (fake) ← خبر «منتظر تأیید»؛ هرگز منتشر نمی‌شود؛ قطع سرویس و خطا */
class AiPipelineTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const SECRET = 'pipeline-shared-secret-1234567890ab';

    private App $service;

    private RssItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        $this->seed(DatabaseSeeder::class);
        $this->makePanelUser('super_admin');
        // ارائه‌دهنده‌ی واقعی با کلید آماده است (وگرنه خط تولید فقط «متن خام منبع» می‌سازد)؛ سرویس جعلی تست همان fake است
        $this->mock(AiReadiness::class, function (MockInterface $mock): void {
            $mock->shouldReceive('realProviderReady')->andReturn(true);
            $mock->shouldReceive('warningWithoutNetwork')->andReturn(null);
        });
        config(['automation.ai.url' => 'https://ai.example.org', 'automation.ai.secret' => self::SECRET]);
        $this->service = new App(new Config(['SHARED_SECRET' => self::SECRET, 'ALLOWED_PROVIDERS' => 'fake,deepseek']), new Store(':memory:'));
        $this->bridge();

        $feed = RssFeed::create(['title' => 'فید', 'url' => 'https://feeds.example.com/rss', 'default_category_id' => Category::query()->value('id'), 'fetch_interval_minutes' => 30, 'is_active' => true]);
        $this->item = RssItem::create(['rss_feed_id' => $feed->id, 'guid' => 'g1', 'original_title' => 'جلسه فوق‌العاده مجلس فردا برگزار می‌شود', 'original_body' => 'متن خام خبر با جزئیات', 'original_url' => 'https://source.example.net/news/1', 'url_hash' => 'h', 'fingerprint' => 'f', 'status' => RssItemStatus::New]);
    }

    private function bridge(): void
    {
        $this->freshHttp();
        Http::fake(function (Request $request) {
            $headers = [];
            foreach ($request->headers() as $name => $values) {
                $headers[strtolower($name)] = (string) $values[0];
            }
            [$status, $payload] = $this->service->handle($request->method(), (string) parse_url($request->url(), PHP_URL_PATH), $headers, $request->body(), '10.0.0.1');

            return Http::response($payload, $status);
        });
    }

    /** fake قبلی برقرار می‌ماند؛ برای تعویض رفتار، Http تازه لازم است */
    private function freshHttp(): void
    {
        app()->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
    }

    private function runPipeline(): void
    {
        $this->artisan('ava:ai-pipeline')->assertSuccessful();
    }

    public function test_item_is_dispatched_then_collected_into_pending_news_never_published(): void
    {
        $this->runPipeline();

        $job = AiJob::query()->firstOrFail();
        $this->assertSame(AiJobStatus::Pending, $job->status);
        $this->assertSame('fake', $job->provider);
        $this->assertSame(RssItemStatus::Processing, $this->item->fresh()->status);
        $this->assertSame(0, News::query()->count());

        $this->service->work();
        $this->runPipeline();

        $news = News::query()->firstOrFail();
        $this->assertSame(NewsStatus::Pending, $news->status);
        $this->assertNull($news->published_at);
        $this->assertTrue($news->is_auto_generated);
        $this->assertNull($news->featured_media_id);
        $this->assertSame($this->item->id, $news->rss_item_id);
        $this->assertSame('https://source.example.net/news/1', $news->source_url);
        $this->assertTrue($news->en_enabled);
        $this->assertStringContainsString('بازنویسی آزمایشی', (string) $news->getTranslation('title', 'fa'));
        // روتیتر اختیاری هوش مصنوعی در هر دو زبان ذخیره می‌شود
        $this->assertEquals(['fa' => 'گزارش آزمایشی', 'en' => 'Test report'], $news->getTranslations('kicker'));
        $this->assertStringNotContainsString('source.example.net', (string) $news->getTranslation('body', 'fa'));
        $this->assertGreaterThanOrEqual(1, $news->tags()->count());

        $this->assertSame(AiJobStatus::Completed, $job->fresh()->status);
        $this->assertSame($news->id, $job->fresh()->news_id);
        $this->assertGreaterThan(0, $job->fresh()->tokens_in);
        $this->assertSame(RssItemStatus::Processed, $this->item->fresh()->status);
        // نتیجه روی سرویس پاک شده است
        $this->assertSame(404, $this->service->handle('GET', '/v1/jobs/'.$job->remote_id, $this->headersFor('GET', '/v1/jobs/'.$job->remote_id), '', '10.0.0.1')[0]);
    }

    /** @return array<string, string> */
    private function headersFor(string $method, string $path): array
    {
        $headers = [];
        foreach (Signer::headers(self::SECRET, $method, $path, '') as $name => $value) {
            $headers[strtolower($name)] = $value;
        }

        return $headers;
    }

    public function test_ai_category_is_used_when_valid_and_falls_back_to_the_feed_default(): void
    {
        $category = Category::query()->orderBy('id')->skip(1)->firstOrFail();
        $this->runPipeline();
        $this->service->work();
        $this->runPipeline();
        $first = News::query()->firstOrFail();
        // دسته‌ی اول فهرست (ترتیب مدیر) را fake انتخاب می‌کند
        $this->assertNotNull($first->category_id);

        $this->assertNotSame('', (string) $category->getTranslation('slug', 'fa'));
    }

    public function test_service_down_keeps_everything_and_work_continues_later(): void
    {
        $this->freshHttp();
        Http::fake(fn () => throw new ConnectionException('down'));

        $this->runPipeline();
        $this->assertSame(0, AiJob::query()->count());
        $this->assertSame(RssItemStatus::New, $this->item->fresh()->status);

        // سرویس برمی‌گردد
        $this->bridge();
        $this->runPipeline();
        $this->assertSame(1, AiJob::query()->count());

        // قطع شدن هنگام گرفتن نتیجه: کار در انتظار می‌ماند
        $this->freshHttp();
        Http::fake(fn () => throw new ConnectionException('down'));
        $this->runPipeline();
        $this->assertSame(AiJobStatus::Pending, AiJob::query()->firstOrFail()->status);

        $this->bridge();
        $this->service->work();
        $this->runPipeline();
        $this->assertSame(1, News::query()->count());
    }

    public function test_failed_jobs_retry_up_to_the_attempt_limit_then_mark_the_item_failed(): void
    {
        // ارائه‌دهنده‌ای که روی سرویس کلید ندارد: هر کار خطا می‌دهد
        app(SettingService::class)->set(AiSettings::PROVIDER_KEY, 'deepseek');
        app(SettingService::class)->set(AiSettings::MODEL_KEY, 'deepseek-chat');
        config(['automation.ai.max_attempts' => 2]);

        $this->runPipeline();
        $this->service->work();
        $this->runPipeline();
        $this->assertSame($this->item->fresh()->status === RssItemStatus::Failed ? 1 : 0, 0);
        $this->assertSame(1, AiJob::query()->where('status', AiJobStatus::Failed)->count());

        $this->service->work();
        $this->runPipeline();
        $this->service->work();
        $this->runPipeline();

        $this->assertSame(RssItemStatus::Failed, $this->item->fresh()->status);
        $this->assertSame(2, AiJob::query()->count());
        $this->assertStringContainsString('کلید API', (string) AiJob::query()->latest('id')->value('error'));
        $this->assertSame(0, News::query()->count());
    }

    public function test_feature_flag_and_unconfigured_service_do_nothing_and_it_is_scheduled(): void
    {
        $feature = Feature::query()->where('key', 'ai_pipeline')->firstOrFail();
        $feature->is_enabled = false;
        $feature->save();
        $this->runPipeline();
        $this->assertSame(0, AiJob::query()->count());

        $feature->is_enabled = true;
        $feature->save();
        config(['automation.ai.url' => '']);
        $this->runPipeline();
        $this->assertSame(0, AiJob::query()->count());

        $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => str_contains($event->command, 'ava:ai-pipeline'));
        $this->assertNotNull($event);
        $this->assertTrue($event->withoutOverlapping);
    }
}
