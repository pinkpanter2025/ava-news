<?php

namespace Tests\Feature\Rss;

use App\Enums\RssItemStatus;
use App\Jobs\FetchRssFeedJob;
use App\Models\Category;
use App\Models\Feature;
use App\Models\News;
use App\Models\RssFeed;
use App\Models\RssItem;
use App\Services\Rss\RssFeedFetcher;
use App\Services\SettingService;
use App\Support\Net\UrlGuard;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** دریافت RSS: ذخیره در rss_items (نه news)، حذف تکراری با لینک/متن/شباهت، بدون تصویر، خطا و صف (با fixture محلی) */
class RssFetchTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://feeds.example.com/rss.xml';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        UrlGuard::resolveUsing(fn (string $host): array => ['93.184.216.34']);
    }

    protected function tearDown(): void
    {
        UrlGuard::resolveUsing(null);

        parent::tearDown();
    }

    private function feed(string $title = 'فید آزمایشی'): RssFeed
    {
        return RssFeed::create(['title' => $title, 'url' => self::URL, 'default_category_id' => Category::query()->value('id'), 'fetch_interval_minutes' => 30, 'is_active' => true]);
    }

    private function fixture(): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/rss-feed.xml'));
    }

    private function fetch(RssFeed $feed): array
    {
        return app(RssFeedFetcher::class)->fetch($feed);
    }

    public function test_items_are_stored_as_raw_items_not_news_and_without_images_or_scripts(): void
    {
        Http::fake([self::URL => Http::response($this->fixture())]);
        $feed = $this->feed();
        $newsBefore = News::query()->count();

        $result = $this->fetch($feed);

        // آیتم ۲ شبیه ۱ (تیتر) و تکراری است؛ آیتم ۴ لینک ناامن دارد و اصلاً خوانده نمی‌شود
        $this->assertSame(['new' => 2, 'duplicates' => 1, 'failed' => false], $result);
        $this->assertSame($newsBefore, News::query()->count());

        // از دو خبر مشابه، قدیمی‌تر (پایین‌تر در فید) می‌ماند
        $this->assertNull(RssItem::query()->where('guid', 'guid-1')->first());
        $kept = RssItem::query()->where('guid', 'guid-2')->first();
        $this->assertNotNull($kept);
        $this->assertSame(RssItemStatus::New, $kept->status);
        $this->assertSame('https://other.example.org/b/9', $kept->original_url);

        $body = (string) RssItem::query()->where('guid', 'guid-3')->value('original_body');
        $this->assertStringNotContainsString('<', $body);
        $this->assertStringNotContainsString('img', $body);
        $this->assertStringNotContainsString('evil', $body);
        $this->assertStringContainsString('متن کامل نرخ ارز', $body);
        $this->assertStringContainsString('بند دوم', $body);
        $this->assertNull($feed->fresh()->last_error);
        $this->assertNotNull($feed->fresh()->last_fetched_at);
    }

    public function test_second_fetch_adds_nothing_and_link_hash_ignores_tracking_params(): void
    {
        Http::fake([self::URL => Http::response($this->fixture())]);
        $feed = $this->feed();
        $this->fetch($feed);

        $again = $this->fetch($feed);
        $this->assertSame(0, $again['new']);
        $this->assertSame(2, RssItem::query()->count());

        // همان خبر با لینک متفاوت در پارامتر رهگیری، تکراری است
        app()->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
        Http::fake([self::URL => Http::response('<rss version="2.0"><channel><item><title>یک تیتر کاملاً دیگر و متفاوت درباره ورزش</title><link>https://news.example.com/a/3?utm_campaign=x</link><guid>other-guid</guid><description>متن</description></item></channel></rss>')]);
        $this->assertSame(1, $this->fetch($feed)['duplicates']);
    }

    public function test_title_similarity_threshold_is_configurable(): void
    {
        $xml = '<rss version="2.0"><channel>'
            .'<item><title>جلسه فوق‌العاده مجلس فردا برگزار می‌شود</title><link>https://a.example.com/1</link><guid>1</guid><description>الف</description></item>'
            .'<item><title>جلسه فوق‌العاده مجلس فردا برگزار خواهد شد</title><link>https://b.example.com/2</link><guid>2</guid><description>ب</description></item>'
            .'</channel></rss>';
        Http::fake([self::URL => Http::response($xml)]);

        app(SettingService::class)->set('rss_title_similarity', 99);
        $this->assertSame(2, $this->fetch($this->feed())['new']);

        RssItem::query()->delete();
        app(SettingService::class)->set('rss_title_similarity', 70);
        $result = $this->fetch(RssFeed::query()->firstOrFail());
        $this->assertSame(['new' => 1, 'duplicates' => 1], ['new' => $result['new'], 'duplicates' => $result['duplicates']]);
    }

    public function test_failure_keeps_old_items_and_records_the_error(): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => Http::response($this->fixture())]);
        $this->fetch($feed);
        $count = RssItem::query()->count();

        app()->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
        Http::fake([self::URL => Http::response('<html>not a feed</html>')]);
        Log::spy();

        $result = $this->fetch($feed);

        $this->assertTrue($result['failed']);
        $this->assertSame($count, RssItem::query()->count());
        $this->assertNotNull($feed->fresh()->last_error);
        $this->assertSame(1, $feed->fresh()->consecutive_failures);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_error_time_is_recorded_and_a_later_success_clears_the_old_error(): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => Http::response('<html>not a feed</html>')]);
        $this->fetch($feed);

        $failed = $feed->fresh();
        $this->assertNotNull($failed->last_error);
        $this->assertNotNull($failed->last_error_at);
        $this->assertNull($failed->last_success_at);

        app()->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
        Http::fake([self::URL => Http::response($this->fixture())]);
        $this->fetch($feed);

        // خطای قدیمی با دریافت موفق پاک می‌شود و زمان موفقیت ثبت می‌شود
        $ok = $feed->fresh();
        $this->assertNull($ok->last_error);
        $this->assertNull($ok->last_error_at);
        $this->assertNotNull($ok->last_success_at);
        $this->assertSame(0, $ok->consecutive_failures);
    }

    public function test_doctype_feeds_and_unsafe_urls_are_rejected(): void
    {
        Http::fake([self::URL => Http::response('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "b">]><rss version="2.0"><channel></channel></rss>')]);
        $feed = $this->feed();
        $this->assertTrue($this->fetch($feed)['failed']);

        UrlGuard::resolveUsing(fn (string $host): array => ['10.0.0.5']);
        $this->assertTrue($this->fetch($feed)['failed']);
    }

    public function test_command_queues_due_active_feeds_respects_feature_and_is_scheduled(): void
    {
        Queue::fake();
        $due = $this->feed();
        $due->last_fetched_at = now()->subMinutes(31);
        $due->save();
        $fresh = RssFeed::create(['title' => 'تازه', 'url' => 'https://feeds.example.com/2', 'default_category_id' => Category::query()->value('id'), 'fetch_interval_minutes' => 30, 'is_active' => true, 'last_fetched_at' => now()->subMinutes(5)]);
        RssFeed::create(['title' => 'غیرفعال', 'url' => 'https://feeds.example.com/3', 'default_category_id' => Category::query()->value('id'), 'fetch_interval_minutes' => 30, 'is_active' => false]);

        $this->artisan('ava:fetch-rss')->assertSuccessful();
        Queue::assertPushed(FetchRssFeedJob::class, 1);
        Queue::assertPushed(FetchRssFeedJob::class, fn (FetchRssFeedJob $job): bool => $job->feedId === $due->id && $job->uniqueId() === (string) $due->id);
        $this->assertNotNull($fresh->id);

        Queue::fake();
        $feature = Feature::query()->where('key', 'auto_rss')->firstOrFail();
        $feature->is_enabled = false;
        $feature->save();
        $this->artisan('ava:fetch-rss')->assertSuccessful();
        Queue::assertNothingPushed();

        $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => str_contains($event->command, 'ava:fetch-rss'));
        $this->assertNotNull($event);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_job_fetches_the_feed(): void
    {
        Http::fake([self::URL => Http::response($this->fixture())]);
        $feed = $this->feed();

        (new FetchRssFeedJob($feed->id))->handle(app(RssFeedFetcher::class));

        $this->assertSame(2, RssItem::query()->count());
    }
}
