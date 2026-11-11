<?php

namespace Tests\Feature\Ai;

use App\Enums\AiJobStatus;
use App\Enums\AiJobType;
use App\Enums\NewsStatus;
use App\Enums\RssItemStatus;
use App\Filament\Pages\AiSettings;
use App\Filament\Resources\News\Pages\ListNews;
use App\Filament\Resources\PendingNews\Pages\ListPendingNews;
use App\Filament\Widgets\ServicesStatusWidget;
use App\Models\AiJob;
use App\Models\Category;
use App\Models\News;
use App\Models\RssFeed;
use App\Models\RssItem;
use App\Models\Tag;
use App\Services\Ai\AiReadiness;
use App\Services\Ai\Pipeline\AiPipeline;
use App\Services\Ai\Pipeline\AutoNewsCreator;
use App\Services\Ai\Pipeline\RawSourceNewsCreator;
use App\Services\Ai\Service\AiServiceClient;
use App\Services\News\NewsFormData;
use App\Services\News\NewsWorkflow;
use App\Services\News\NewsWorkflowException;
use App\Services\Rss\RssFullTextFetcher;
use App\Services\SettingService;
use App\Support\Net\UrlGuard;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** «متن خام منبع – نیاز به بازنویسی»: ساخت، قفل انتشار در همه‌ی لایه‌ها، برداشتن قفل، تبدیل fake و فرمان بازنویسی */
class RawSourceNewsTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const RAW_LABEL = 'متن خام منبع – نیاز به بازنویسی';

    private RssFeed $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->seed(DatabaseSeeder::class);
        Cache::flush();
        $this->feed = RssFeed::create(['title' => 'فید آزمایشی', 'url' => 'https://example.test/rss', 'default_category_id' => Category::query()->first()->id]);
    }

    protected function tearDown(): void
    {
        UrlGuard::resolveUsing(null);

        parent::tearDown();
    }

    private function item(string $title = 'تیتر اصلی منبع', string $body = "بند اول متن منبع است و کمی بلند.\nبند دوم متن منبع <script>alert(1)</script> است.", string $guid = 'g1'): RssItem
    {
        return RssItem::create(['rss_feed_id' => $this->feed->id, 'guid' => $guid, 'original_title' => $title, 'original_body' => $body, 'original_url' => 'https://news.example.test/a/'.$guid, 'fingerprint' => $guid, 'status' => RssItemStatus::New]);
    }

    private function raw(?RssItem $item = null): News
    {
        $this->withoutFetch();

        return app(RawSourceNewsCreator::class)->create($item ?? $this->item(), fetchFull: false);
    }

    private function withoutFetch(): void
    {
        $this->mock(RssFullTextFetcher::class, fn (MockInterface $mock) => $mock->shouldReceive('fetch')->andReturn(null));
    }

    // ---- ساخت ----

    public function test_pipeline_without_real_provider_creates_locked_raw_source_news_with_original_text(): void
    {
        $this->withoutFetch();
        $item = $this->item();

        // ارائه‌دهنده‌ی پیش‌فرض fake است: هیچ کار هوش مصنوعی فرستاده نمی‌شود
        Http::fake();
        $this->artisan('ava:ai-pipeline')->assertSuccessful();

        $news = News::query()->where('rss_item_id', $item->id)->firstOrFail();
        $this->assertTrue($news->is_raw_source);
        $this->assertTrue($news->is_auto_generated);
        $this->assertSame(NewsStatus::Pending, $news->status);
        $this->assertNull($news->featured_media_id);
        $this->assertSame('تیتر اصلی منبع', $news->getTranslation('title', 'fa'));
        $this->assertStringContainsString('<p>بند اول متن منبع است و کمی بلند.</p>', $news->getTranslation('body', 'fa'));
        $this->assertStringNotContainsString('<script', $news->getTranslation('body', 'fa'));
        $this->assertStringContainsString('بند اول', $news->getTranslation('lead', 'fa'));
        $this->assertSame('https://news.example.test/a/g1', $news->source_url);
        $this->assertSame($this->feed->default_category_id, $news->category_id);
        $this->assertSame(RssItemStatus::Processed, $item->fresh()->status);
        $this->assertSame(0, AiJob::query()->count());
        Http::assertNothingSent();

        // اجرای دوباره خبر دوم نمی‌سازد
        $item->update(['status' => RssItemStatus::New]);
        $this->artisan('ava:ai-pipeline')->assertSuccessful();
        $this->assertSame(1, News::query()->where('rss_item_id', $item->id)->count());
    }

    public function test_feed_without_default_category_uses_the_hidden_no_category(): void
    {
        $this->feed->update(['default_category_id' => null]);

        $news = $this->raw();

        $category = Category::query()->findOrFail($news->category_id);
        $this->assertSame('بدون دسته', $category->getTranslation('name', 'fa'));
        $this->assertFalse($category->is_active);
    }

    public function test_with_a_ready_real_provider_the_pipeline_dispatches_to_ai_instead_of_creating_raw_news(): void
    {
        $this->mock(AiReadiness::class, fn (MockInterface $mock) => $mock->shouldReceive('realProviderReady')->andReturn(true));
        $this->mock(AiPipeline::class, function (MockInterface $mock): void {
            $mock->shouldReceive('collect')->once()->andReturn(0);
            $mock->shouldReceive('dispatchNew')->once()->andReturn(2);
            $mock->shouldReceive('createRawFromNew')->never();
        });

        $this->artisan('ava:ai-pipeline')->assertSuccessful();
    }

    public function test_short_rss_summary_reads_full_text_only_from_the_source_page_and_never_downloads_images(): void
    {
        UrlGuard::resolveUsing(fn (string $host): array => ['93.184.216.34']);
        $paragraph = str_repeat('این یک بند کامل از متن خبر در صفحه‌ی منبع است. ', 3);
        Http::fake(['news.example.test/*' => Http::response('<html><body><nav><p>'.str_repeat('منو ', 30).'</p></nav><article><img src="https://img.example.test/a.jpg"><p>'.$paragraph.'</p><p>'.$paragraph.' دوم</p></article></body></html>', 200, ['Content-Type' => 'text/html'])]);

        $news = app(RawSourceNewsCreator::class)->create($this->item(body: 'خلاصه‌ی کوتاه'));

        $body = $news->getTranslation('body', 'fa');
        $this->assertSame(2, substr_count($body, '<p>'));
        $this->assertStringContainsString('بند کامل از متن خبر', $body);
        $this->assertStringNotContainsString('منو', $body);
        $this->assertStringNotContainsString('<img', $body);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'img.example.test'));
    }

    public function test_full_text_extractor_ignores_navigation_and_media_and_too_short_pages(): void
    {
        $fetcher = new RssFullTextFetcher;

        $this->assertNull($fetcher->extract('<html><body><p>کوتاه</p></body></html>'));
        $this->assertNull($fetcher->extract(''));
        $html = '<div><p>'.str_repeat('الف ', 30).'</p></div><section><video src="x.mp4"></video><p>'.str_repeat('متن اصلی خبر ', 10).'</p><p>'.str_repeat('ادامه‌ی متن خبر ', 10).'</p></section>';
        $text = (string) $fetcher->extract($html);
        $this->assertStringContainsString('متن اصلی خبر', $text);
        $this->assertStringContainsString("\n\n", $text);
    }

    public function test_full_text_requests_are_at_least_one_second_apart_for_the_same_host(): void
    {
        UrlGuard::resolveUsing(fn (string $host): array => ['93.184.216.34']);
        Http::fake(['*' => Http::response('<p>x</p>', 200)]);
        $fetcher = new RssFullTextFetcher;

        $start = microtime(true);
        $fetcher->fetch('https://slow.example.test/a');
        $fetcher->fetch('https://slow.example.test/b');

        $this->assertGreaterThanOrEqual(0.95, microtime(true) - $start);
    }

    public function test_full_text_fetch_refuses_private_addresses(): void
    {
        Http::fake();

        $this->assertNull((new RssFullTextFetcher)->fetch('http://127.0.0.1/secret'));
        Http::assertNothingSent();
    }

    // ---- قفل انتشار ----

    public function test_every_publishing_path_is_locked_for_raw_source_news_even_for_super_admin(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $news = $this->raw();
        $workflow = app(NewsWorkflow::class);

        foreach ([
            fn () => $workflow->publish($news->fresh(), $admin),
            fn () => $workflow->schedule($news->fresh(), $admin, now()->addDay()),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('باید قفل می‌شد');
            } catch (NewsWorkflowException $exception) {
                $this->assertSame('این خبر متن خام منبع است و باید بازنویسی شود.', $exception->getMessage());
            }
        }

        // عملیات گروهی: در گزارش ناموفق می‌آید و منتشر نمی‌شود
        $workflow->publishMany(collect([$news->fresh()]), $admin);
        $this->assertSame(NewsStatus::Pending, $news->fresh()->status);

        // ذخیره‌ی مستقیم مدل (ایمپورت، زمان‌بند و هر کد دیگر)
        $model = $news->fresh();
        $model->status = NewsStatus::Published;
        $this->expectException(NewsWorkflowException::class);
        $model->save();
    }

    public function test_database_check_constraint_blocks_even_raw_sql(): void
    {
        $news = $this->raw();

        $this->expectException(QueryException::class);
        DB::table('news')->where('id', $news->id)->update(['status' => 'published']);
    }

    public function test_database_check_constraint_blocks_locking_a_published_news_with_raw_sql(): void
    {
        $published = $this->makeNews($this->makePanelUser('editor'), NewsStatus::Published);

        $this->expectException(QueryException::class);
        DB::table('news')->where('id', $published->id)->update(['is_raw_source' => 1]);
    }

    public function test_scheduled_command_never_publishes_raw_source_news(): void
    {
        $news = $this->raw();

        $this->artisan('ava:publish-scheduled')->assertSuccessful();

        $this->assertSame(NewsStatus::Pending, $news->fresh()->status);
    }

    public function test_publish_and_schedule_buttons_are_disabled_in_panel_with_a_reason(): void
    {
        $news = $this->raw();
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(ListNews::class)
            ->assertTableActionDisabled('publish', $news)
            ->assertTableActionDisabled('schedule', $news);
        Livewire::test(ListPendingNews::class)->assertTableActionDisabled('publish', $news);
    }

    // ---- نمایش در پنل ----

    public function test_red_badge_and_filter_exist_in_news_list_and_pending_queue(): void
    {
        $raw = $this->raw();
        $normal = $this->makeNews($this->makePanelUser('editor'), NewsStatus::Pending);
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(ListNews::class)
            ->assertTableColumnStateSet('raw_source', self::RAW_LABEL, $raw)
            ->filterTable('raw_source', true)
            ->assertCanSeeTableRecords([$raw])
            ->assertCanNotSeeTableRecords([$normal]);
        Livewire::test(ListPendingNews::class)->assertTableColumnStateSet('raw_source', self::RAW_LABEL, $raw);
    }

    // ---- عمومی نیست ----

    public function test_raw_source_news_is_not_public_anywhere_and_source_link_stays_hidden(): void
    {
        $raw = $this->raw();
        $this->assertStringContainsString('is_raw_source', News::query()->published()->toSql());
        $this->assertFalse($raw->shouldBeSearchable());
        $this->assertArrayNotHasKey('source_url', $raw->toArray());
        $this->assertArrayNotHasKey('is_raw_source', $raw->toArray());

        $this->get($raw->publicPath())->assertNotFound();
        $this->get('/n/'.$raw->id)->assertNotFound();
        $this->get('/search?q='.urlencode('تیتر اصلی منبع'))->assertOk()->assertDontSee('تیتر اصلی منبع');
        $this->get('/rss.xml')->assertOk()->assertDontSee('تیتر اصلی منبع');
        $this->get('/sitemap.xml')->assertOk();
        $this->get('/sitemap-news-1.xml')->assertDontSee('/news/'.$raw->id.'/');
        $this->get('/sitemap-google-news.xml')->assertDontSee('/news/'.$raw->id.'/');
    }

    // ---- برداشتن قفل ----

    public function test_ai_rewrite_updates_the_same_news_unlocks_it_and_keeps_it_pending_without_image(): void
    {
        $news = $this->raw();
        $result = ['title' => 'تیتر بازنویسی‌شده', 'lead' => 'لید تازه', 'body_html' => '<p>متن بازنویسی‌شده</p>', 'seo_title' => 'سئو', 'seo_description' => 'توضیح', 'focus_keyword' => 'کلید', 'tags' => ['برچسب تازه']];

        $rewritten = app(AutoNewsCreator::class)->rewrite($news, $result);

        $this->assertSame($news->id, $rewritten->id);
        $this->assertSame(1, News::query()->count());
        $this->assertFalse($rewritten->is_raw_source);
        $this->assertSame(NewsStatus::Pending, $rewritten->status);
        $this->assertNull($rewritten->featured_media_id);
        $this->assertSame('تیتر بازنویسی‌شده', $rewritten->getTranslation('title', 'fa'));
        $this->assertSame(1, Tag::query()->count());
        $this->assertDatabaseHas('activity_log', ['event' => 'raw_source_rewritten']);
    }

    public function test_pipeline_collect_rewrites_the_existing_raw_news_instead_of_creating_a_second_one(): void
    {
        $item = $this->item();
        $news = $this->raw($item);
        $job = new AiJob;
        $job->rss_item_id = $item->id;
        $job->type = AiJobType::Rewrite;
        $job->status = AiJobStatus::Pending;
        $job->remote_id = 'remote-1';
        $job->provider = 'claude';
        $job->model = 'claude-sonnet-5-5';
        $job->save();
        config(['automation.ai.url' => 'https://ai.example.org', 'automation.ai.secret' => str_repeat('s', 40)]);
        Http::fake(['ai.example.org/v1/jobs/remote-1' => Http::response(['status' => 'done', 'usage' => ['tokens_in' => 10, 'tokens_out' => 20], 'result' => ['title' => 'تیتر هوشمند', 'lead' => 'لید', 'body_html' => '<p>متن هوشمند</p>', 'seo_title' => 'a', 'seo_description' => 'b', 'focus_keyword' => 'c', 'tags' => []]]), 'ai.example.org/*' => Http::response([], 200)]);

        $this->assertSame(1, app(AiPipeline::class)->collect());

        $this->assertSame(1, News::query()->count());
        $this->assertFalse($news->fresh()->is_raw_source);
        $this->assertSame('تیتر هوشمند', $news->fresh()->getTranslation('title', 'fa'));
    }

    public function test_editor_can_unlock_manually_with_the_checkbox_and_it_is_logged_but_reporter_cannot(): void
    {
        $news = $this->raw();
        $payload = ['title' => ['fa' => 'تیتر ویرایش‌شده', 'en' => null], 'lead' => ['fa' => 'لید', 'en' => null], 'body' => ['fa' => '<p>متن کاملاً بازنویسی‌شده</p>', 'en' => null], 'category_id' => $news->category_id, 'raw_source_rewritten' => true];

        // بدون تیک: قفل می‌ماند
        $editor = $this->makePanelUser('editor');
        app(NewsFormData::class)->save($news->fresh(), ['raw_source_rewritten' => false] + $payload, $editor);
        $this->assertTrue($news->fresh()->is_raw_source);

        // خبرنگار (زیر دبیر) حتی با تیک نمی‌تواند (و اجازه‌ی ویرایش خبر دیگران را هم ندارد)
        $reporter = $this->makePanelUser('reporter');
        try {
            app(NewsFormData::class)->save($news->fresh(), $payload, $reporter);
        } catch (\Throwable) {
            // ممنوعیت دسترسی هم قابل‌قبول است
        }
        $this->assertTrue($news->fresh()->is_raw_source);

        // دبیر با تیک: قفل برداشته و در لاگ ثبت می‌شود؛ هنوز «منتظر تأیید» و بدون تصویر
        app(NewsFormData::class)->save($news->fresh(), $payload, $editor);
        $fresh = $news->fresh();
        $this->assertFalse($fresh->is_raw_source);
        $this->assertSame(NewsStatus::Pending, $fresh->status);
        $this->assertDatabaseHas('activity_log', ['event' => 'raw_source_released', 'causer_id' => $editor->id]);
    }

    // ---- تبدیل خبرهای fake ----

    public function test_convert_command_replaces_fake_text_with_the_original_and_locks_even_published_ones(): void
    {
        $this->withoutFetch();
        $editor = $this->makePanelUser('editor');
        $fakeItem = $this->item('تیتر واقعی منبع', 'متن واقعی منبع که باید جایگزین شود.', 'f1');
        $fake = $this->makeNews($editor, NewsStatus::Published, ['title' => ['fa' => 'بازنویسی آزمایشی: تیتر', 'en' => 'x'], 'body' => ['fa' => '<p>متن آزمایشی</p>', 'en' => '<p>x</p>'], 'is_auto_generated' => true, 'rss_item_id' => $fakeItem->id, 'en_enabled' => false]);
        $fake->tags()->attach(Tag::create(['name' => ['fa' => 'آزمایش'], 'slug' => 'azmayesh'])->id);
        $this->aiJob($fakeItem, $fake, 'fake');

        $realItem = $this->item('تیتر خبر واقعی', 'متن', 'r1');
        $realNews = $this->makeNews($editor, NewsStatus::Pending, ['rss_item_id' => $realItem->id, 'is_auto_generated' => true]);
        $this->aiJob($realItem, $realNews, 'claude');

        $this->artisan('ava:convert-fake-news', ['--dry-run' => true])->expectsOutputToContain('1')->assertSuccessful();
        $this->assertFalse($fake->fresh()->is_raw_source);

        $this->artisan('ava:convert-fake-news', ['--no-fetch' => true])->assertSuccessful();

        $converted = $fake->fresh();
        $this->assertTrue($converted->is_raw_source);
        $this->assertSame(NewsStatus::Pending, $converted->status);
        $this->assertSame('تیتر واقعی منبع', $converted->getTranslation('title', 'fa'));
        $this->assertStringContainsString('متن واقعی منبع', $converted->getTranslation('body', 'fa'));
        $this->assertStringNotContainsString('آزمایشی', $converted->getTranslation('body', 'fa'));
        $this->assertSame(0, $converted->tags()->count());
        $this->assertFalse($realNews->fresh()->is_raw_source, 'خبر ارائه‌دهنده‌ی واقعی دست نمی‌خورد');
        $this->get($converted->publicPath())->assertNotFound();

        // اجرای دوباره: چیزی برای تبدیل نیست
        $this->artisan('ava:convert-fake-news', ['--no-fetch' => true])->expectsOutputToContain('تبدیل‌نشده: 0')->assertSuccessful();
    }

    private function aiJob(RssItem $item, News $news, string $provider): void
    {
        $job = new AiJob;
        $job->rss_item_id = $item->id;
        $job->news_id = $news->id;
        $job->type = AiJobType::Rewrite;
        $job->status = AiJobStatus::Completed;
        $job->provider = $provider;
        $job->model = $provider.'-1';
        $job->save();
    }

    // ---- فرمان بازنویسی ----

    public function test_rewrite_command_refuses_without_a_real_provider_and_supports_dry_run_and_limit(): void
    {
        $this->raw($this->item(guid: 'a1'));
        $this->raw($this->item(guid: 'a2'));

        $this->artisan('ava:rewrite-raw-news')->assertFailed();

        $this->mock(AiReadiness::class, fn (MockInterface $mock) => $mock->shouldReceive('realProviderReady')->andReturn(true));
        $this->mock(AiPipeline::class, fn (MockInterface $mock) => $mock->shouldReceive('dispatchItems')->once()->withArgs(fn ($items): bool => $items->count() === 1)->andReturn(1));

        $this->artisan('ava:rewrite-raw-news', ['--dry-run' => true])->expectsOutputToContain('در این اجرا: 2')->assertSuccessful();
        $this->artisan('ava:rewrite-raw-news', ['--limit' => 1])->assertSuccessful();
    }

    // ---- آمادگی و هشدار ----

    public function test_readiness_requires_real_provider_with_registered_key_and_warns_otherwise(): void
    {
        config(['automation.ai.url' => 'https://ai.example.org', 'automation.ai.secret' => str_repeat('k', 40)]);
        $readiness = fn (): AiReadiness => new AiReadiness(app(AiServiceClient::class));

        // fake هرگز آماده نیست
        $this->assertFalse($readiness()->realProviderReady());
        $this->assertSame(AiReadiness::WARNING, $readiness()->warning());

        app(SettingService::class)->set(AiSettings::PROVIDER_KEY, 'claude');
        $configured = false;
        Http::fake(function () use (&$configured) {
            return Http::response(['providers' => ['claude' => ['configured' => $configured, 'source' => 'panel']], 'encryption' => true]);
        });

        AiReadiness::forget();
        $this->assertFalse($readiness()->realProviderReady());

        $configured = true;
        AiReadiness::forget();
        $this->assertTrue($readiness()->realProviderReady());
        $this->assertNull($readiness()->warning());
    }

    public function test_warning_is_shown_on_ai_settings_and_dashboard_until_a_real_key_exists(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(AiSettings::class)->assertSee(AiReadiness::WARNING);
        Livewire::test(ServicesStatusWidget::class)->assertSee(AiReadiness::WARNING);
    }
}
