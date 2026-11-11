<?php

namespace Tests\Feature\Import;

use App\Enums\NewsStatus;
use App\Jobs\FetchOldImageJob;
use App\Models\ImportBatch;
use App\Models\ImportMapEntry;
use App\Models\Media;
use App\Models\News;
use App\Models\Redirect;
use App\Services\Import\OldSite\OldImageFetcher;
use App\Services\Import\OldSite\OldImagePlanner;
use App\Services\Import\OldSite\OldSiteThrottle;
use App\Services\Import\OldSite\RetryableFetchException;
use App\Services\Import\SqliteBackupSource;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PDO;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** دانلود عکس خبرهای واردشده از سایت قبلی خودمان: فقط آن دامنه، مؤدبانه، قابل ادامه و امن */
class OldImagesTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private string $file;

    private ImportBatch $batch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->seed(DatabaseSeeder::class);
        config(['ava-import.old_site.interval_ms' => 0]);
        // DNS واقعی در تست نیست؛ IP عمومی ثابت (محافظ SSRF همچنان روی آن اجرا می‌شود)
        $this->partialMock(OldSiteThrottle::class, fn (MockInterface $mock) => $mock->shouldReceive('resolve')->andReturn(['93.184.216.34']));
        $this->file = tempnam(sys_get_temp_dir(), 'old').'.sqlite3';
        $this->batch = ImportBatch::query()->create(['file_name' => 'x.sqlite3', 'file_hash' => str_repeat('a', 64), 'status' => 'completed']);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);

        parent::tearDown();
    }

    private function jpeg(int $w = 80, int $h = 60): string
    {
        $image = imagecreatetruecolor($w, $h);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    /**
     * @param  list<array<string, mixed>>  $articles
     */
    private function makeSource(array $articles): void
    {
        $pdo = new PDO('sqlite:'.$this->file);
        $pdo->exec('CREATE TABLE articles (id TEXT, title TEXT, image TEXT, status TEXT, content TEXT)');
        foreach ($articles as $row) {
            $pdo->prepare('INSERT INTO articles VALUES (?,?,?,?,?)')->execute([$row['id'], $row['title'] ?? 't', $row['image'] ?? '', $row['status'] ?? 'published', $row['content'] ?? '<p>x</p>']);
        }
    }

    /** خبر واردشده‌ی بی‌تصویر («منتظر تأیید») و ردیف نگاشتش */
    private function importedNews(string $sourceId, NewsStatus $status = NewsStatus::Pending, string $title = 'خبر قدیمی'): News
    {
        $news = $this->makeNews($this->makePanelUser('editor'), NewsStatus::Draft, ['title' => ['fa' => $title.' '.$sourceId], 'published_at' => '2026-05-02 10:00:00'], withImage: false);
        $news->forceFill(['status' => $status->value])->saveQuietly();
        ImportMapEntry::query()->create(['batch_id' => $this->batch->id, 'entity' => 'news', 'source_key' => $sourceId, 'target_id' => $news->id, 'created' => true]);

        return $news;
    }

    private function entry(string $sourceId): ImportMapEntry
    {
        return ImportMapEntry::query()->where('entity', 'news')->where('source_key', $sourceId)->firstOrFail();
    }

    private function plan(?int $limit = null, bool $persist = true): array
    {
        $source = SqliteBackupSource::open($this->file);

        try {
            return app(OldImagePlanner::class)->plan($source, $limit, persist: $persist);
        } finally {
            $source->close();
        }
    }

    // ---- برنامه‌ریزی و آدرس واقعی ----

    public function test_plan_stores_the_real_article_url_and_classifies_images(): void
    {
        $this->importedNews('own00001');
        $this->importedNews('ext00002');
        $this->importedNews('non00003');
        $this->importedNews('rel00004');
        $this->makeSource([
            ['id' => 'own00001', 'image' => '/uploads/images/a.jpg'],
            ['id' => 'ext00002', 'image' => 'https://newsmedia.tasnimnews.ir/x.jpg'],
            ['id' => 'non00003', 'image' => ''],
            ['id' => 'rel00004', 'image' => 'https://www.bartarnews.com/uploads/images/b.jpg'],
        ]);

        $dry = $this->plan(persist: false);
        $this->assertNull($this->entry('own00001')->meta);
        $this->assertSame(2, $dry['counts']['pending']);

        $plan = $this->plan();

        $this->assertSame(2, $plan['counts']['pending']);
        $this->assertSame(1, $plan['counts']['external_domain']);
        $this->assertSame(1, $plan['counts']['no_image']);
        $this->assertSame('https://bartarnews.com/?article=own00001', $this->entry('own00001')->meta['url']);
        $this->assertSame('pending', $this->entry('own00001')->meta['status']);
        $this->assertSame('external_domain_or_invalid', $this->entry('ext00002')->meta['reason']);
        $this->assertSame('no_image', $this->entry('non00003')->meta['reason']);
        $this->assertSame('pending', $this->entry('rel00004')->meta['status']);

        // --limit
        $this->assertCount(1, $this->plan(limit: 1)['pending']);
    }

    // ---- دانلود و وصل کردن ----

    public function test_image_is_downloaded_processed_attached_and_status_is_restored_without_repeating_the_download(): void
    {
        Http::fake(['bartarnews.com/*' => Http::response($this->jpeg(), 200, ['Content-Type' => 'image/jpeg'])]);
        $news = $this->importedNews('own00001');
        $this->makeSource([['id' => 'own00001', 'image' => '/uploads/images/a.jpg', 'status' => 'published']]);
        $this->plan();

        $status = app(OldImageFetcher::class)->fetch($this->entry('own00001'));

        $this->assertSame('done', $status);
        $news->refresh();
        $this->assertNotNull($news->featured_media_id);
        $this->assertSame(NewsStatus::Published, $news->status);
        $this->assertSame('2026-05-02 10:00:00', $news->published_at?->format('Y-m-d H:i:s'));
        $media = Media::query()->findOrFail($news->featured_media_id);
        $this->assertSame('خبر قدیمی own00001', $media->getTranslation('alt', 'fa'));
        $this->assertSame('image/webp', $media->mime);
        $this->assertTrue(Storage::disk('public')->exists($media->pathForSize('medium')));
        $this->assertTrue(Storage::disk('public')->exists($media->pathForSize('original')));
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://bartarnews.com/uploads/images/a.jpg' && str_contains($request->header('User-Agent')[0], 'AvaNewsBot'));

        // اجرای دوباره: هیچ درخواست تازه‌ای نمی‌رود
        $this->assertSame('done', app(OldImageFetcher::class)->fetch($this->entry('own00001')->fresh()));
        Http::assertSentCount(1);
    }

    public function test_oversized_image_is_shrunk_to_4000_pixels_instead_of_being_rejected(): void
    {
        // ۵۰۰۰×۱۰۰ فقط ۰٫۵ مگاپیکسل است ولی ضلعش از ۴۰۰۰ بیشتر است؛ باید رد نشود و کوچک شود
        Http::fake(['bartarnews.com/*' => Http::response($this->jpeg(5000, 100), 200)]);
        $news = $this->importedNews('big00001');
        $this->makeSource([['id' => 'big00001', 'image' => '/uploads/images/big.jpg', 'status' => 'pending']]);
        $this->plan();

        $this->assertSame('done', app(OldImageFetcher::class)->fetch($this->entry('big00001')));

        $media = Media::query()->findOrFail($news->refresh()->featured_media_id);
        $this->assertLessThanOrEqual(4000, (int) $media->width);
        $this->assertGreaterThan(0, (int) $media->width);
    }

    public function test_only_published_in_source_goes_back_to_published_others_keep_their_state(): void
    {
        Http::fake(['bartarnews.com/*' => Http::response($this->jpeg(), 200)]);
        $draft = $this->importedNews('drf00001', NewsStatus::Draft);
        $scheduled = $this->importedNews('sch00002');
        $this->makeSource([['id' => 'drf00001', 'image' => '/uploads/a.jpg', 'status' => 'draft'], ['id' => 'sch00002', 'image' => '/uploads/b.jpg', 'status' => 'scheduled']]);
        $this->plan();

        app(OldImageFetcher::class)->fetch($this->entry('drf00001'));
        app(OldImageFetcher::class)->fetch($this->entry('sch00002'));

        $this->assertSame(NewsStatus::Draft, $draft->fresh()?->status);
        $this->assertSame(NewsStatus::Pending, $scheduled->fresh()?->status);
        $this->assertNotNull($draft->fresh()?->featured_media_id);
    }

    public function test_news_that_already_has_an_image_is_never_downloaded_again(): void
    {
        Http::fake();
        $news = $this->importedNews('has00001');
        $news->forceFill(['featured_media_id' => $this->makeMedia()->id])->saveQuietly();
        $this->makeSource([['id' => 'has00001', 'image' => '/uploads/a.jpg']]);

        $this->plan();

        $this->assertSame('already_has_image', $this->entry('has00001')->meta['reason']);
        Http::assertNothingSent();
    }

    // ---- فقط دامنه‌ی خودمان، نوع و حجم ----

    public function test_redirect_to_another_domain_is_refused_and_never_requested(): void
    {
        Http::fake([
            'bartarnews.com/*' => Http::response('', 302, ['Location' => 'https://evil.example/x.jpg']),
            'evil.example/*' => Http::response($this->jpeg(), 200),
        ]);
        $this->importedNews('own00001');
        $this->makeSource([['id' => 'own00001', 'image' => '/uploads/a.jpg']]);
        $this->plan();

        $this->assertSame('failed', app(OldImageFetcher::class)->fetch($this->entry('own00001')));

        $this->assertSame('domain_not_allowed', $this->entry('own00001')->meta['reason']);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'evil.example'));
    }

    public function test_only_real_jpg_png_webp_up_to_the_size_limit_are_accepted(): void
    {
        Http::fakeSequence('bartarnews.com/*')
            ->push('GIF89a'.str_repeat("\0", 50), 200, ['Content-Type' => 'image/jpeg'])   // gif با نوع دروغ
            ->push('<html><script>alert(1)</script></html>', 200, ['Content-Type' => 'image/png'])
            ->push($this->jpeg(400, 400), 200);
        $this->importedNews('gif00001');
        $this->importedNews('htm00002');
        $this->importedNews('big00003');
        $this->makeSource([['id' => 'gif00001', 'image' => '/u/a.jpg'], ['id' => 'htm00002', 'image' => '/u/b.png'], ['id' => 'big00003', 'image' => '/u/c.jpg']]);
        $this->plan();

        $fetcher = app(OldImageFetcher::class);
        $this->assertSame('failed', $fetcher->fetch($this->entry('gif00001')));
        $this->assertSame('failed', $fetcher->fetch($this->entry('htm00002')));
        $this->assertSame('invalid_image', $this->entry('gif00001')->meta['reason']);
        $this->assertSame('invalid_image', $this->entry('htm00002')->meta['reason']);

        config(['ava-import.old_site.max_bytes' => 500]);
        $this->assertSame('failed', $fetcher->fetch($this->entry('big00003')));
        $this->assertSame('too_large', $this->entry('big00003')->meta['reason']);
        $this->assertSame(0, Media::query()->count());
    }

    // ---- خطاها، تلاش دوباره و توقف خودکار ----

    public function test_not_found_is_permanent_and_transient_errors_are_retried_then_marked_failed(): void
    {
        Http::fakeSequence('bartarnews.com/*')->push('', 404)->push('', 429)->push('', 503);
        $this->importedNews('nf000001');
        $this->importedNews('rate0002');
        $this->makeSource([['id' => 'nf000001', 'image' => '/u/a.jpg'], ['id' => 'rate0002', 'image' => '/u/b.jpg']]);
        $this->plan();
        $fetcher = app(OldImageFetcher::class);

        $this->assertSame('failed', $fetcher->fetch($this->entry('nf000001')));
        $this->assertSame('not_found', $this->entry('nf000001')->meta['reason']);

        foreach ([429, 503] as $unused) {
            try {
                $fetcher->fetch($this->entry('rate0002'));
                $this->fail('باید خطای گذرا می‌داد');
            } catch (RetryableFetchException) {
                // خبر هنوز «در انتظار» است و دوباره امتحان می‌شود
                $this->assertSame('pending', $this->entry('rate0002')->meta['status']);
            }
        }

        // تلاش‌ها تمام شد: job خبر را ناموفق ثبت می‌کند (با --retry-failed دوباره)
        (new FetchOldImageJob($this->entry('rate0002')->id))->failed(new RetryableFetchException('x'));
        $this->assertSame('retries_exhausted', $this->entry('rate0002')->meta['reason']);
        $this->assertSame([30, 60, 120, 300, 600], (new FetchOldImageJob(1))->backoff());
    }

    public function test_too_many_consecutive_failures_halt_all_requests_for_a_while_without_burning_tries(): void
    {
        config(['ava-import.old_site.halt_after_failures' => 3, 'ava-import.old_site.halt_minutes' => 10]);
        $throttle = app(OldSiteThrottle::class);
        $throttle->reset();

        $this->assertFalse($throttle->failure());
        $throttle->success();
        $this->assertFalse($throttle->failure());
        $this->assertFalse($throttle->failure());
        $this->assertTrue($throttle->failure());
        $this->assertGreaterThan(500, $throttle->haltedSeconds());

        $this->importedNews('hlt00001');
        $this->makeSource([['id' => 'hlt00001', 'image' => '/u/a.jpg']]);
        $this->plan();
        $this->mock(OldImageFetcher::class, fn (MockInterface $mock) => $mock->shouldNotReceive('fetch'));

        $job = new FetchOldImageJob($this->entry('hlt00001')->id);
        $job->withFakeQueueInteractions();
        $job->handle(app(OldImageFetcher::class), $throttle);

        $job->assertReleased();
        $throttle->reset();
    }

    public function test_requests_are_spaced_by_the_minimum_interval(): void
    {
        config(['ava-import.old_site.interval_ms' => 250]);
        $throttle = new OldSiteThrottle;
        $throttle->reset();

        $start = microtime(true);
        $throttle->wait();
        $throttle->wait();
        $throttle->wait();

        $this->assertGreaterThanOrEqual(0.45, microtime(true) - $start);
        $throttle->reset();
    }

    // ---- عکس داخل متن ----

    public function test_own_domain_body_images_are_restored_in_place_and_other_domains_are_never_downloaded(): void
    {
        Http::fake([
            'bartarnews.com/*' => Http::response($this->jpeg(120, 90), 200),
            'cdn.other.example/*' => Http::response($this->jpeg(), 200),
        ]);
        $news = $this->importedNews('bod00001');
        $html = '<p>پیش از عکس</p><img src="https://bartarnews.com/uploads/images/in-body.jpg" alt="x"><p>بعد از عکس</p><img src="https://cdn.other.example/a.jpg">';
        $this->makeSource([['id' => 'bod00001', 'image' => '/uploads/images/main.jpg', 'status' => 'published', 'content' => $html]]);

        $this->assertSame(1, $this->plan()['counts']['body_images']);
        app(OldImageFetcher::class)->fetch($this->entry('bod00001'));

        $body = $news->fresh()?->getTranslation('body', 'fa') ?? '';
        $this->assertMatchesRegularExpression('#<p>پیش از عکس</p>\s*<img[^>]+src="/storage/media/[^"]+"#u', $body);
        $this->assertStringContainsString('بعد از عکس', $body);
        $this->assertStringNotContainsString('other.example', $body);
        $this->assertSame(1, $this->entry('bod00001')->meta['body_images_restored']);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'cdn.other.example'));
    }

    // ---- فرمان و ریدایرکت آدرس واقعی ----

    public function test_command_dry_run_sends_nothing_and_sync_run_fetches_and_removes_guessed_redirects(): void
    {
        Http::fake(['bartarnews.com/*' => Http::response($this->jpeg(), 200)]);
        $news = $this->importedNews('cmd00001', NewsStatus::Pending);
        $guess = Redirect::query()->create(['from_path' => '/article/old-slug', 'to_path' => $news->publicPath(), 'status_code' => 301]);
        ImportMapEntry::query()->create(['batch_id' => $this->batch->id, 'entity' => 'redirect', 'source_key' => 'cmd00001', 'target_id' => $guess->id, 'created' => true]);
        $manual = Redirect::query()->create(['from_path' => '/manual', 'to_path' => '/x', 'status_code' => 301]);
        $this->makeSource([['id' => 'cmd00001', 'image' => '/uploads/images/a.jpg', 'status' => 'published']]);

        $this->artisan('ava:fetch-old-images', ['--source' => $this->file, '--dry-run' => true])->expectsOutputToContain('https://bartarnews.com/?article=cmd00001')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertNull($this->entry('cmd00001')->meta);
        $this->assertTrue(Redirect::query()->whereKey($guess->id)->exists());

        $this->artisan('ava:fetch-old-images', ['--source' => $this->file, '--sync' => true])->assertSuccessful();

        $this->assertSame('done', $this->entry('cmd00001')->meta['status']);
        $this->assertSame(NewsStatus::Published, $news->fresh()?->status);
        $this->assertFalse(Redirect::query()->whereKey($guess->id)->exists());
        $this->assertTrue(Redirect::query()->whereKey($manual->id)->exists());
        $this->artisan('ava:fetch-old-images', ['--report' => true])->expectsOutputToContain('done')->assertSuccessful();

        // اجرای دوباره درخواستی نمی‌فرستد
        $this->artisan('ava:fetch-old-images', ['--source' => $this->file, '--sync' => true])->assertSuccessful();
        Http::assertSentCount(1);
        $this->artisan('ava:fetch-old-images')->assertExitCode(2);
    }

    public function test_command_queues_jobs_when_not_sync_and_respects_limit(): void
    {
        Queue::fake();
        $this->importedNews('que00001');
        $this->importedNews('que00002');
        $this->makeSource([['id' => 'que00001', 'image' => '/u/a.jpg'], ['id' => 'que00002', 'image' => '/u/b.jpg']]);

        $this->artisan('ava:fetch-old-images', ['--source' => $this->file, '--limit' => 1])->assertSuccessful();

        Queue::assertPushed(FetchOldImageJob::class, 1);
    }

    public function test_legacy_query_url_redirects_permanently_to_the_published_news(): void
    {
        $published = $this->importedNews('leg00001', NewsStatus::Draft);
        $published->forceFill(['status' => 'published', 'featured_media_id' => $this->makeMedia()->id, 'published_at' => now()->subDay()])->saveQuietly();
        $draft = $this->importedNews('leg00002', NewsStatus::Draft);

        $this->get('/?article=leg00001')->assertRedirect($published->publicPath())->assertStatus(301);
        // پیش‌نویس، شناسه‌ی ناشناس و شناسه‌ی نامعتبر: صفحه‌ی اصلی عادی (بدون ریدایرکت)
        $this->get('/?article=leg00002')->assertOk();
        $this->get('/?article=unknown99')->assertOk();
        $this->get('/?article=../../etc')->assertOk();
        $this->assertNotNull($draft);
    }
}
