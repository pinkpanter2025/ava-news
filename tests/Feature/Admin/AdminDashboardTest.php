<?php

namespace Tests\Feature\Admin;

use App\Enums\AiJobType;
use App\Enums\NewsStatus;
use App\Enums\ServiceHealth;
use App\Filament\Resources\News\NewsResource;
use App\Filament\Resources\News\Pages\ListNews;
use App\Filament\Resources\PendingNews\PendingNewsResource;
use App\Filament\Widgets\MyTasksWidget;
use App\Filament\Widgets\ServicesStatusWidget;
use App\Filament\Widgets\VisitsChartWidget;
use App\Models\AiJob;
use App\Models\Category;
use App\Models\Media;
use App\Models\News;
use App\Models\PriceSource;
use App\Models\RssFeed;
use App\Models\User;
use App\Models\VisitDailyStat;
use App\Services\Ai\AiReadiness;
use App\Services\Backup\BackupCatalog;
use App\Services\Backup\BackupSchedule;
use App\Services\Dashboard\DashboardAudience;
use App\Services\Dashboard\DashboardInsights;
use App\Services\Dashboard\DashboardStats;
use App\Services\SettingService;
use App\Support\Admin\DashboardLinks;
use App\Support\PersianFormat;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** تست داشبورد پنل: دسترسی هر نقش، آمار خبرنگار، کش ۵ دقیقه‌ای، وضعیت سرویس‌ها و امنیت خروجی */
class AdminDashboardTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        // دیسک پشتیبان‌ها جعلی و خالی تا پشتیبان‌های واقعی روی این رایانه وضعیت داشبورد را عوض نکنند
        Storage::fake(BackupCatalog::DISK);
        Cache::flush();
    }

    /** @return array<string, array{string}> */
    public static function roles(): array
    {
        return [
            'reporter' => ['reporter'],
            'editor' => ['editor'],
            'chief_editor' => ['chief_editor'],
            'super_admin' => ['super_admin'],
        ];
    }

    #[DataProvider('roles')]
    public function test_dashboard_renders_for_every_role(string $role): void
    {
        $this->actingAs($this->makePanelUser($role), 'admin')
            ->get($this->dashboardUrl())
            ->assertOk()
            ->assertSee('بازدید امروز')
            ->assertSee('کارهای من')
            ->assertSee('دسترسی سریع');
    }

    #[DataProvider('roles')]
    public function test_empty_database_shows_zero_and_no_data_message(string $role): void
    {
        $this->actingAs($this->makePanelUser($role), 'admin')
            ->get($this->dashboardUrl())
            ->assertOk()
            ->assertSee('داده‌ای ثبت نشده')
            ->assertSee('۰');
    }

    public function test_confidential_cards_are_not_in_html_for_reporter_and_editor(): void
    {
        $users = [$this->makePanelUser('reporter'), $this->makePanelUser('editor')];

        foreach ($users as $user) {
            $this->actingAs($user, 'admin')
                ->get($this->dashboardUrl())
                ->assertOk()
                ->assertDontSee('هزینه هوش مصنوعی امروز')
                ->assertDontSee('سلامت سیستم');

            $this->assertFalse(ServicesStatusWidget::canView());
        }
    }

    public function test_confidential_cards_are_visible_for_chief_editor_and_super_admin(): void
    {
        $users = [$this->makePanelUser('chief_editor'), $this->makePanelUser('super_admin')];

        foreach ($users as $user) {
            $this->actingAs($user, 'admin')->get($this->dashboardUrl())->assertOk();
            Livewire::test(ServicesStatusWidget::class)
                ->assertSee('هزینه هوش مصنوعی امروز')
                ->assertSee('سلامت سیستم');

            $this->assertTrue(ServicesStatusWidget::canView());
        }
    }

    public function test_pending_card_links_to_approval_queue_for_editor_and_to_own_filtered_list_for_reporter(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $this->assertSame(PendingNewsResource::getUrl(), DashboardLinks::pendingNews());
        Livewire::test(MyTasksWidget::class)->assertSeeHtml('href="'.PendingNewsResource::getUrl().'"');

        // خبرنگار صف تأیید ندارد؛ لینکش فهرست اخبار با فیلتر «منتظر تأیید» است
        $reporter = $this->makePanelUser('reporter');
        $this->actingAs($reporter, 'admin');
        $reporterUrl = (string) DashboardLinks::pendingNews();
        $this->assertStringStartsWith(NewsResource::getUrl(), $reporterUrl);
        $this->assertStringContainsString('pending', $reporterUrl);
        $this->assertStringNotContainsString('pending-news', $reporterUrl);

        // صفحه لینک‌شده واقعاً باز می‌شود و فقط خبرهای منتظر تأیید خود خبرنگار را نشان می‌دهد
        $mine = $this->makeNews($reporter, NewsStatus::Pending);
        $draft = $this->makeNews($reporter, NewsStatus::Draft);
        $this->get($reporterUrl)->assertOk();
        Livewire::withQueryParams(['filters' => ['status' => ['value' => 'pending']]])
            ->test(ListNews::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$draft]);
    }

    public function test_reporter_sees_only_own_news_stats(): void
    {
        $mine = $this->makePanelUser('reporter');
        $other = $this->makePanelUser('reporter');

        $myPending = $this->makeNews($mine, NewsStatus::Pending);
        $otherPending = $this->makeNews($other, NewsStatus::Pending);
        $myPublished = $this->makeNews($mine, NewsStatus::Published, now());
        $this->makeNews($other, NewsStatus::Published, now());
        $this->makeNews($other, NewsStatus::Published, now());
        $this->recordVisits($myPublished, today()->toDateString(), 7);
        $this->recordVisits($otherPending, today()->toDateString(), 100);

        $stats = app(DashboardStats::class);
        $mineOverview = $stats->overview(DashboardAudience::for($mine));
        $otherOverview = $stats->overview(DashboardAudience::for($other));

        $this->assertSame(['visits_today' => 7, 'published_today' => 1, 'pending_news' => 1], $mineOverview);
        // کش خبرنگار اول نباید به خبرنگار دوم نشت کند
        $this->assertSame(['visits_today' => 100, 'published_today' => 2, 'pending_news' => 1], $otherOverview);

        // «کارهای من» خبرنگار فقط خبرهای منتظر خودش را می‌شمارد
        $tasks = collect(app(DashboardInsights::class)->tasks(DashboardAudience::for($mine), false))->keyBy('key');
        $this->assertSame(1, $tasks['pending_news']['count']);
        $this->assertNotSame($myPending->id, $otherPending->id);
    }

    public function test_editor_sees_overall_stats(): void
    {
        $author = $this->makePanelUser('reporter');
        $this->makeNews($author, NewsStatus::Pending);
        $this->makeNews($this->makePanelUser('reporter'), NewsStatus::Pending);

        $editor = $this->makePanelUser('editor');

        $this->assertSame(2, app(DashboardStats::class)->overview(DashboardAudience::for($editor))['pending_news']);
    }

    public function test_results_are_cached_for_five_minutes(): void
    {
        $audience = DashboardAudience::for($this->makePanelUser('editor'));
        $stats = app(DashboardStats::class);

        $stats->overview($audience);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $stats->overview($audience);
        $this->assertCount(0, DB::getQueryLog(), 'فراخوانی دوم باید از کش بیاید');

        $this->travel(DashboardStats::CACHE_TTL + 1)->seconds();
        DB::flushQueryLog();
        $stats->overview($audience);
        $this->assertNotEmpty(DB::getQueryLog(), 'بعد از ۵ دقیقه کش باید منقضی شود');
    }

    public function test_chart_has_seven_persian_labeled_days_with_zero_fill(): void
    {
        // دوشنبه ۱۱ آبان ۱۴۰۵
        $this->travelTo(now()->setDate(2026, 11, 2)->setTime(12, 0));
        $news = $this->makeNews($this->makePanelUser('reporter'), NewsStatus::Published, now());
        $this->recordVisits($news, '2026-11-02', 5);
        $this->recordVisits($news, '2026-11-01', 3);
        $this->recordVisits($news, '2026-10-20', 99); // خارج از بازه

        $chart = app(DashboardStats::class)->visitsChart(DashboardAudience::for($this->makePanelUser('editor')));

        $this->assertCount(7, $chart['labels']);
        $this->assertSame([0, 0, 0, 0, 0, 3, 5], $chart['data']);
        $this->assertSame('دوشنبه ۰۸/۱۱', $chart['labels'][6]);
        $this->assertMatchesRegularExpression('/^\S+ [۰-۹]{2}\/[۰-۹]{2}$/u', $chart['labels'][0]);

        $this->actingAs($this->makePanelUser('editor'), 'admin');
        Livewire::test(VisitsChartWidget::class)->assertOk();
    }

    public function test_today_boundary_uses_tehran_timezone(): void
    {
        $author = $this->makePanelUser('reporter');
        $this->travelTo(now()->setDate(2026, 11, 2)->setTime(0, 30));
        $this->makeNews($author, NewsStatus::Published, now()->subHour()); // دیروز ۲۳:۳۰ تهران
        $this->makeNews($author, NewsStatus::Published, now());

        $this->assertSame(1, app(DashboardStats::class)->overview(DashboardAudience::for($author))['published_today']);
        $this->assertSame('Asia/Tehran', config('app.timezone'));
    }

    public function test_ai_cost_warns_when_over_budget(): void
    {
        app(SettingService::class)->set('ai_daily_budget_usd', 0.5);
        AiJob::create(['type' => AiJobType::Rewrite, 'cost' => 0.7]);
        AiJob::create(['type' => AiJobType::Seo, 'cost' => 0.1]);

        $cost = app(DashboardStats::class)->aiCost();
        $this->assertEqualsWithDelta(0.8, $cost['spent'], 0.0001);
        $this->assertTrue($cost['is_over_budget']);

        $this->actingAs($this->makePanelUser('chief_editor'), 'admin');
        // در «سلامت سیستم» هزینه‌ی بیش از سقف قرمز است و نوار پیشرفت پر می‌شود
        $item = collect(app(DashboardStats::class)->servicesStatus())->keyBy('key')['ai_cost'];
        $this->assertSame(ServiceHealth::Error, $item['health']);
        $this->assertSame(100, $item['meter']);
        Livewire::test(ServicesStatusWidget::class)->assertSee('دلار از سقف');
    }

    public function test_ai_cost_default_budget_is_one_dollar(): void
    {
        $this->assertEqualsWithDelta(1.0, app(DashboardStats::class)->aiCost()['budget'], 0.0001);
    }

    public function test_services_show_error_labels_with_text_and_escape_error_messages(): void
    {
        RssFeed::create(['title' => 'فید خراب', 'url' => 'https://example.test/rss', 'last_error' => '<script>alert(1)</script> '.str_repeat('x', 500)]);
        RssFeed::create(['title' => 'فید سالم', 'url' => 'https://example.test/ok']);
        PriceSource::create(['name' => 'منبع قیمت خراب', 'url' => 'https://example.test/p', 'last_error' => 'timeout']);

        $services = collect(app(DashboardStats::class)->servicesStatus())->keyBy('key');
        $this->assertSame(ServiceHealth::Warning, $services['rss']['health']);
        $this->assertSame(ServiceHealth::Warning, $services['price']['health']);
        $this->assertSame(ServiceHealth::NotConfigured, $services['ai']['health']);
        $this->assertLessThanOrEqual(140, mb_strlen($services['rss']['details'][0]));

        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        Livewire::test(ServicesStatusWidget::class)
            ->assertSee('فید خراب')
            ->assertSee('منبع قیمت خراب')
            ->assertSee('هشدار')
            ->assertSee('خطا')
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_all_feeds_failing_is_error_and_healthy_state_is_green(): void
    {
        RssFeed::create(['title' => 'تنها فید', 'url' => 'https://example.test/rss', 'last_error' => 'boom']);
        config(['automation.ai.url' => 'https://ai.example.org', 'automation.ai.secret' => 'dashboard-test-secret-123456789']);
        $this->mock(AiReadiness::class, fn (MockInterface $mock) => $mock->shouldReceive('warningWithoutNetwork')->andReturn(null));

        $services = collect(app(DashboardStats::class)->servicesStatus())->keyBy('key');

        $this->assertSame(ServiceHealth::Error, $services['rss']['health']);
        $this->assertSame(ServiceHealth::Healthy, $services['ai']['health']);
        $this->assertSame(ServiceHealth::NotConfigured, $services['price']['health']);
    }

    public function test_api_key_never_appears_in_output(): void
    {
        config(['automation.ai.url' => 'https://ai.internal.example.org', 'automation.ai.secret' => 'sk-super-secret-key-123']);

        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        Livewire::test(ServicesStatusWidget::class)
            ->assertSee('آزمایشی')
            ->assertDontSee('sk-super-secret-key-123')
            ->assertDontSee('ai.internal.example.org');
    }

    public function test_backup_status_follows_the_panel_schedule_not_the_old_monitor(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        Livewire::test(ServicesStatusWidget::class)->assertSee('آخرین بکاپ');

        $status = fn (): array => collect(app(DashboardStats::class)->servicesStatus())->firstWhere('key', 'backup');

        // هنوز هیچ پشتیبانی نیست و نوبت اولیه در مهلت است: خاکستری
        app(BackupSchedule::class)->save(['full' => ['enabled' => false], 'db' => ['enabled' => true, 'frequency' => 'daily', 'time' => '03:00']]);
        $this->travelTo(now()->setTime(4, 0));
        Cache::flush();
        $this->assertSame(ServiceHealth::NotConfigured, $status()['health']);
        $this->assertSame('هنوز بکاپی ثبت نشده', $status()['summary']);

        // هر دو نوع خاموش
        app(BackupSchedule::class)->save(['full' => ['enabled' => false], 'db' => ['enabled' => false]]);
        Cache::flush();
        $this->assertSame('زمان‌بندی پشتیبان‌گیری خاموش است', $status()['summary']);
    }

    public function test_overdue_backup_turns_status_to_error_with_text_and_fresh_backup_is_healthy(): void
    {
        // فقط‌دیتابیس هر شب ۰۳:۰۰؛ ساعت ۱۰ صبح و بدون هیچ پشتیبانی یعنی عقب‌افتاده
        app(BackupSchedule::class)->save(['full' => ['enabled' => false], 'db' => ['enabled' => true, 'frequency' => 'daily', 'time' => '03:00']]);
        $this->travelTo(now()->setTime(10, 0));

        // پشتیبانِ دیروز هست ولی امروز ۰۳:۰۰ نساخته: قرمز
        $this->putBackup('db', now()->subDay()->setTime(3, 0));
        Cache::flush();
        $status = collect(app(DashboardStats::class)->servicesStatus())->firstWhere('key', 'backup');
        $this->assertSame(ServiceHealth::Error, $status['health']);

        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        Livewire::test(ServicesStatusWidget::class)->assertSee('آخرین بکاپ')->assertSee('عقب افتاده');

        // پشتیبان همان ساعت ۰۳:۰۰ ساخته شده باشد: سالم
        $this->putBackup('db', now()->setTime(3, 0));
        Cache::flush();
        $status = collect(app(DashboardStats::class)->servicesStatus())->firstWhere('key', 'backup');
        $this->assertSame(ServiceHealth::Healthy, $status['health']);
    }

    /** مجموعه‌ی پشتیبان ساختگی روی دیسک تستی (فقط meta که کاتالوگ می‌خواند) */
    private function putBackup(string $type, CarbonInterface $at): void
    {
        Storage::fake(BackupCatalog::DISK);
        $name = "ava-news-{$type}-".$at->format('Y-m-d-H-i-s');
        Storage::disk(BackupCatalog::DISK)->put(BackupCatalog::DIRECTORY."/{$name}.zip", 'zip');
        Storage::disk(BackupCatalog::DISK)->put(BackupCatalog::DIRECTORY."/{$name}.manifest.json", '{}');
        Storage::disk(BackupCatalog::DISK)->put(BackupCatalog::DIRECTORY."/{$name}.meta.json", json_encode(['name' => $name, 'type' => $type, 'created_at' => $at->toIso8601String(), 'parts' => ["{$name}.zip"], 'counts' => []]));
    }

    public function test_no_backup_is_reported_as_not_configured_and_missed_first_run_as_warning(): void
    {
        app(BackupSchedule::class)->save(['full' => ['enabled' => false], 'db' => ['enabled' => true, 'frequency' => 'daily', 'time' => '03:00']]);
        $this->travelTo(now()->setTime(10, 0));
        $missed = collect(app(DashboardStats::class)->servicesStatus())->firstWhere('key', 'backup');
        $this->assertSame(ServiceHealth::Warning, $missed['health']);

        Cache::flush();
        $this->travelTo(now()->setTime(4, 0));
        $backup = collect(app(DashboardStats::class)->servicesStatus())->firstWhere('key', 'backup');

        $this->assertSame(ServiceHealth::NotConfigured, $backup['health']);
        $this->assertSame('هنوز بکاپی ثبت نشده', $backup['summary']);
    }

    public function test_unconfigured_services_are_gray_and_overall_says_not_set_up_yet(): void
    {
        app(BackupSchedule::class)->save(['full' => ['enabled' => false], 'db' => ['enabled' => true, 'frequency' => 'daily', 'time' => '03:00']]);
        $this->travelTo(now()->setTime(4, 0));

        $services = collect(app(DashboardStats::class)->servicesStatus());
        $this->assertTrue($services->every(fn (array $service): bool => $service['health'] === ServiceHealth::NotConfigured));

        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        Livewire::test(ServicesStatusWidget::class)
            ->assertSee('تنظیم نشده')
            ->assertSee('وضعیت کلی: هنوز راه‌اندازی نشده')
            ->assertDontSee('وضعیت کلی: خطا');
    }

    public function test_overall_ignores_unconfigured_services(): void
    {
        $this->assertSame(ServiceHealth::Healthy, ServiceHealth::worst(ServiceHealth::NotConfigured, ServiceHealth::Healthy));
        $this->assertSame(ServiceHealth::Error, ServiceHealth::worst(ServiceHealth::NotConfigured, ServiceHealth::Error, ServiceHealth::Healthy));
        $this->assertSame(ServiceHealth::NotConfigured, ServiceHealth::worst(ServiceHealth::NotConfigured, ServiceHealth::NotConfigured));
    }

    public function test_persian_format_helpers(): void
    {
        $this->assertSame('۱۲۳۴', PersianFormat::digits(1234));
        $this->assertSame('۱٬۲۳۴٫۵', PersianFormat::number(1234.5, 1));
        $this->assertSame('۱۴۰۵/۰۸/۱۱', PersianFormat::date(now()->setDate(2026, 11, 2)));
        $this->assertSame('—', PersianFormat::date(null));
    }

    /** خبر نمونه با عنوان یکتا */
    private function makeNews(User $author, NewsStatus $status, ?\DateTimeInterface $publishedAt = null): News
    {
        $this->sequence++;
        $category = Category::query()->first() ?? Category::create(['name' => ['fa' => 'سیاسی', 'en' => 'Politics'], 'slug' => ['fa' => 'siasi', 'en' => 'politics']]);

        return News::create([
            'title' => ['fa' => "عنوان نمونه {$this->sequence}", 'en' => "Sample {$this->sequence}"],
            'body' => ['fa' => 'متن', 'en' => 'body'],
            'slug' => ['fa' => "khabar-{$this->sequence}", 'en' => "news-{$this->sequence}"],
            'status' => $status,
            'category_id' => $category->id,
            'author_id' => $author->id,
            'published_at' => $publishedAt,
            // خبر منتشرشده یا زمان‌بندی‌شده بدون تصویر اصلی ذخیره نمی‌شود
            'featured_media_id' => $this->sharedMedia()->id,
        ]);
    }

    private ?Media $sharedMediaRecord = null;

    /** یک رکورد تصویر مشترک برای خبرهای نمونه */
    private function sharedMedia(): Media
    {
        return $this->sharedMediaRecord ??= Media::create([
            'path' => 'media/test/dashboard.webp',
            'disk' => 'public',
            'mime' => 'image/webp',
            'size' => 1000,
            'width' => 100,
            'height' => 80,
        ]);
    }

    private function recordVisits(News $news, string $date, int $views): void
    {
        VisitDailyStat::create([
            'visitable_type' => $news->getMorphClass(),
            'visitable_id' => $news->id,
            'date' => $date,
            'views' => $views,
            'unique_visitors' => $views,
        ]);
    }
}
