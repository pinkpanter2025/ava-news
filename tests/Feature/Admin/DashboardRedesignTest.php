<?php

namespace Tests\Feature\Admin;

use App\Enums\CommentStatus;
use App\Enums\NewsStatus;
use App\Enums\ServiceHealth;
use App\Filament\Resources\News\Pages\ListNews;
use App\Filament\Widgets\CategoryShareChartWidget;
use App\Filament\Widgets\DashboardSummaryWidget;
use App\Filament\Widgets\MyTasksWidget;
use App\Filament\Widgets\QuickAccessWidget;
use App\Filament\Widgets\RecentActivityWidget;
use App\Filament\Widgets\ScheduledTodayWidget;
use App\Filament\Widgets\ServicesStatusWidget;
use App\Filament\Widgets\TopNewsWidget;
use App\Filament\Widgets\VisitsChartWidget;
use App\Models\Comment;
use App\Models\ContactMessage;
use App\Models\News;
use App\Models\User;
use App\Services\Dashboard\DashboardAudience;
use App\Services\Dashboard\DashboardInsights;
use App\Support\Admin\Sparkline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** بازطراحی داشبورد: بخش‌ها به تفکیک نقش، درستی عددها، لینک‌ها، کش و بدون N+1 */
class DashboardRedesignTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        Cache::flush();
    }

    private function visits(News $news, int $daysAgo, int $views): void
    {
        DB::table('visit_daily_stats')->insert([
            'visitable_type' => News::class,
            'visitable_id' => $news->id,
            'date' => now()->subDays($daysAgo)->toDateString(),
            'views' => $views,
            'unique_visitors' => $views,
        ]);
    }

    private function published(User $author, array $overrides = []): News
    {
        return $this->makeNews($author, NewsStatus::Published, $overrides + ['published_at' => now()->subHour()]);
    }

    /** @return array<string, array{string, list<string>, list<string>}> */
    public static function sections(): array
    {
        $always = [DashboardSummaryWidget::class, MyTasksWidget::class, QuickAccessWidget::class];
        $editor = [VisitsChartWidget::class, TopNewsWidget::class, ScheduledTodayWidget::class, CategoryShareChartWidget::class];

        return [
            'reporter' => ['reporter', $always, [...$editor, ServicesStatusWidget::class, RecentActivityWidget::class]],
            'editor' => ['editor', [...$always, ...$editor], [ServicesStatusWidget::class, RecentActivityWidget::class]],
            'chief_editor' => ['chief_editor', [...$always, ...$editor, ServicesStatusWidget::class], [RecentActivityWidget::class]],
            'super_admin' => ['super_admin', [...$always, ...$editor, ServicesStatusWidget::class, RecentActivityWidget::class], []],
        ];
    }

    /**
     * @param  list<class-string>  $visible
     * @param  list<class-string>  $hidden
     */
    #[DataProvider('sections')]
    public function test_sections_follow_the_role(string $role, array $visible, array $hidden): void
    {
        $this->actingAs($this->makePanelUser($role), 'admin');

        foreach ($visible as $widget) {
            $this->assertTrue($widget::canView(), "{$role} باید {$widget} را ببیند");
        }
        foreach ($hidden as $widget) {
            $this->assertFalse($widget::canView(), "{$role} نباید {$widget} را ببیند");
        }

        $this->get($this->dashboardUrl())->assertOk()->assertSee('بازدید امروز')->assertSee('کارهای من');
    }

    public function test_summary_cards_numbers_and_change_against_yesterday(): void
    {
        $author = $this->makePanelUser('reporter');
        $editor = $this->makePanelUser('editor');
        $today = $this->published($author);
        $this->published($author, ['published_at' => now()->subDays(2)]);
        $this->makeNews($author, NewsStatus::Pending);
        $this->makeNews($author, NewsStatus::Pending);
        Comment::create(['news_id' => $today->id, 'body' => 'نظر', 'status' => CommentStatus::Pending]);
        $this->visits($today, 0, 150);
        $this->visits($today, 1, 100);

        $cards = collect(app(DashboardInsights::class)->summary(DashboardAudience::for($editor)))->keyBy('key');

        $this->assertSame(150, $cards['visits']['value']);
        $this->assertSame(50.0, $cards['visits']['change']);
        $this->assertSame('good', $cards['visits']['tone']);
        $this->assertSame(1, $cards['published']['value']);
        $this->assertSame(2, $cards['pending_news']['value']);
        $this->assertSame('warn', $cards['pending_news']['tone']);
        $this->assertSame(1, $cards['pending_comments']['value']);
        // روند ۷ روزه: امروز آخرین عضو است
        $this->assertCount(7, $cards['visits']['series']);
        $this->assertSame([0, 0, 0, 0, 0, 100, 150], $cards['visits']['series']);

        $this->actingAs($editor, 'admin');
        Livewire::test(DashboardSummaryWidget::class)->assertSee('▲')->assertSee('نسبت به دیروز')->assertSee('۱۵۰');
    }

    public function test_visits_drop_is_red_and_no_yesterday_means_no_percentage(): void
    {
        $news = $this->published($this->makePanelUser('reporter'));
        $this->visits($news, 0, 40);
        $this->visits($news, 1, 100);
        $editor = DashboardAudience::for($this->makePanelUser('editor'));

        $card = collect(app(DashboardInsights::class)->summary($editor))->firstWhere('key', 'visits');
        $this->assertSame(-60.0, $card['change']);
        $this->assertSame('bad', $card['tone']);

        DB::table('visit_daily_stats')->where('date', now()->subDay()->toDateString())->delete();
        Cache::flush();
        $card = collect(app(DashboardInsights::class)->summary($editor))->firstWhere('key', 'visits');
        $this->assertNull($card['change']);
    }

    public function test_reporter_cards_only_count_own_news_and_have_no_comment_card(): void
    {
        $mine = $this->makePanelUser('reporter');
        $other = $this->makePanelUser('reporter');
        $this->makeNews($mine, NewsStatus::Pending);
        $this->makeNews($other, NewsStatus::Pending);
        $this->makeNews($other, NewsStatus::Pending);

        $cards = collect(app(DashboardInsights::class)->summary(DashboardAudience::for($mine)))->keyBy('key');

        $this->assertSame(1, $cards['pending_news']['value']);
        $this->assertArrayNotHasKey('pending_comments', $cards->all());
    }

    public function test_my_tasks_counts_links_and_live_updates(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $editor = $this->makePanelUser('editor');
        $this->makeNews($reporter, NewsStatus::Pending, [], withImage: false);
        $this->makeNews($reporter, NewsStatus::Draft, [], withImage: false);
        $this->makeNews($reporter, NewsStatus::Draft);
        $news = $this->published($reporter);
        Comment::create(['news_id' => $news->id, 'body' => 'نظر', 'status' => CommentStatus::Pending]);
        ContactMessage::create(['name' => 'علی', 'email' => 'a@example.com', 'subject' => 'موضوع', 'body' => 'متن پیام تماس']);
        ContactMessage::create(['name' => 'رضا', 'email' => 'r@example.com', 'subject' => 'موضوع', 'body' => 'متن پیام خوانده', 'is_read' => true]);

        $tasks = collect(app(DashboardInsights::class)->tasks(DashboardAudience::for($editor), true))->keyBy('key');
        $this->assertSame(1, $tasks['pending_news']['count']);
        $this->assertSame(2, $tasks['needs_image']['count']);
        $this->assertSame(1, $tasks['pending_comments']['count']);
        $this->assertSame(1, $tasks['unread_contacts']['count']);

        $this->actingAs($editor, 'admin');
        Livewire::test(MyTasksWidget::class)
            ->assertSeeHtml('filters%5Bneeds_image%5D%5BisActive%5D=1')
            ->assertSeeHtml('filters%5Bstatus%5D%5Bvalue%5D=pending')
            ->assertSeeHtml('filters%5Bis_read%5D%5Bvalue%5D=0');

        // کارهای من کش ندارد: با اقدام فوراً کم می‌شود
        ContactMessage::query()->where('is_read', false)->firstOrFail()->forceFill(['is_read' => true])->save();
        $tasks = collect(app(DashboardInsights::class)->tasks(DashboardAudience::for($editor), true))->keyBy('key');
        $this->assertSame(0, $tasks['unread_contacts']['count']);
    }

    public function test_reporter_tasks_hide_comments_and_contacts(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $keys = array_column(app(DashboardInsights::class)->tasks(DashboardAudience::for($reporter), false), 'key');

        $this->assertSame(['pending_news', 'needs_image'], $keys);
    }

    public function test_needs_image_filter_lists_only_unpublished_news_without_image(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $without = $this->makeNews($editor, NewsStatus::Draft, [], withImage: false);
        $with = $this->makeNews($editor, NewsStatus::Draft);

        Livewire::withQueryParams(['filters' => ['needs_image' => ['isActive' => true]]])
            ->test(ListNews::class)
            ->assertCanSeeTableRecords([$without])
            ->assertCanNotSeeTableRecords([$with]);
    }

    public function test_quick_access_links_depend_on_role(): void
    {
        $this->actingAs($this->makePanelUser('reporter'), 'admin');
        Livewire::test(QuickAccessWidget::class)->assertSee('افزودن خبر')->assertDontSee('خبر فوری');

        $this->actingAs($this->makePanelUser('editor'), 'admin');
        Livewire::test(QuickAccessWidget::class)->assertSee('افزودن خبر')->assertSee('خبر فوری');
    }

    public function test_visits_chart_has_seven_and_thirty_day_series(): void
    {
        $news = $this->published($this->makePanelUser('reporter'));
        $this->visits($news, 0, 5);
        $this->visits($news, 20, 7);

        $seven = app(DashboardInsights::class)->visitsSeries(7);
        $thirty = app(DashboardInsights::class)->visitsSeries(30);

        $this->assertCount(7, $seven['data']);
        $this->assertCount(30, $thirty['data']);
        $this->assertSame(5, $seven['data'][6]);
        $this->assertSame(0, array_sum(array_slice($seven['data'], 0, 6)));
        $this->assertSame(12, array_sum($thirty['data']));

        $this->actingAs($this->makePanelUser('editor'), 'admin');
        Livewire::test(VisitsChartWidget::class)->assertOk()->set('filter', '30')->assertOk();
    }

    public function test_top_news_today_and_week_and_scheduled_today(): void
    {
        $author = $this->makePanelUser('reporter');
        $hot = $this->published($author, ['title' => ['fa' => 'خبر داغ امروز', 'en' => 'Hot']]);
        $old = $this->published($author, ['title' => ['fa' => 'خبر هفته', 'en' => 'Week']]);
        $this->visits($hot, 0, 90);
        $this->visits($old, 3, 500);
        $scheduled = $this->makeNews($author, NewsStatus::Scheduled, ['published_at' => now()->endOfDay()->subMinute(), 'title' => ['fa' => 'خبر برنامه‌ریزی‌شده', 'en' => 'Sched']]);
        $this->makeNews($author, NewsStatus::Scheduled, ['published_at' => now()->addDays(2)]);

        $insights = app(DashboardInsights::class);
        $this->assertSame(['خبر داغ امروز'], array_column($insights->topNews('today'), 'title'));
        $this->assertSame(['خبر هفته', 'خبر داغ امروز'], array_column($insights->topNews('week'), 'title'));
        $this->assertSame([$scheduled->id], array_column($insights->scheduledToday(), 'id'));

        $this->actingAs($this->makePanelUser('editor'), 'admin');
        Livewire::test(TopNewsWidget::class)->assertSee('خبر داغ امروز')->assertSee('۵۰۰ بازدید');
        Livewire::test(ScheduledTodayWidget::class)->assertSee('خبر برنامه‌ریزی‌شده');
    }

    public function test_category_share_groups_small_categories_into_other(): void
    {
        $author = $this->makePanelUser('reporter');
        foreach (range(1, 8) as $i) {
            $category = $this->makeCategory("دسته {$i}");
            $news = $this->published($author, ['category_id' => $category->id]);
            $this->visits($news, 0, 100 - $i);
        }

        $share = app(DashboardInsights::class)->categoryShare();

        $this->assertCount(7, $share['labels']);
        $this->assertSame('سایر', $share['labels'][6]);
        $this->assertSame('دسته 1', $share['labels'][0]);
        $this->assertSame(array_sum([99, 98, 97, 96, 95, 94, 93, 92]), array_sum($share['data']));
    }

    public function test_services_include_queue_and_ai_cost_with_meter(): void
    {
        $insights = app(DashboardInsights::class);

        // صف همزمان (تست) نیاز به کارگر ندارد: تنظیم نشده
        $this->assertSame(ServiceHealth::NotConfigured, $insights->queueStatus()['health']);

        config(['queue.default' => 'database']);
        Cache::flush();
        DB::table('failed_jobs')->insert(['uuid' => 'u1', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);
        $queue = $insights->queueStatus();
        $this->assertSame(ServiceHealth::Warning, $queue['health']);
        $this->assertStringContainsString('۱ کار ناموفق', $queue['summary']);

        $this->actingAs($this->makePanelUser('chief_editor'), 'admin');
        Livewire::test(ServicesStatusWidget::class)->assertSee('صف کارها')->assertSee('هزینه هوش مصنوعی امروز');
    }

    public function test_recent_activity_lists_ten_latest_staff_actions(): void
    {
        $staff = $this->makePanelUser('editor');
        foreach (range(1, 12) as $i) {
            activity('news')->causedBy($staff)->log("اقدام شماره {$i}");
        }
        activity('system')->log('اقدام سیستمی بدون کاربر');

        $rows = app(DashboardInsights::class)->recentActivity();

        $this->assertCount(10, $rows);
        $this->assertSame('اقدام شماره 12', $rows[0]['what']);
        $this->assertSame($staff->name, $rows[0]['who']);
        $this->assertNotContains('اقدام سیستمی بدون کاربر', array_column($rows, 'what'));
        $this->assertSame(13, Activity::query()->count());

        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        Livewire::test(RecentActivityWidget::class)->assertSee('اقدام شماره 12');
    }

    public function test_insights_are_cached_five_minutes_and_queries_stay_flat(): void
    {
        $audience = DashboardAudience::for($this->makePanelUser('editor'));
        $insights = app(DashboardInsights::class);
        $news = $this->published($this->makePanelUser('reporter'));
        $this->visits($news, 0, 10);

        $insights->summary($audience);
        $insights->topNews('week');
        $insights->categoryShare();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $insights->summary($audience);
        $insights->topNews('week');
        $insights->categoryShare();
        $this->assertCount(0, DB::getQueryLog(), 'فراخوانی دوم باید از کش بیاید');

        // تعداد کوئری به تعداد خبر وابسته نیست (بدون N+1)
        Cache::flush();
        DB::flushQueryLog();
        $insights->topNews('week');
        $before = count(DB::getQueryLog());
        foreach (range(1, 6) as $i) {
            $extra = $this->published($this->makePanelUser('reporter'));
            $this->visits($extra, 0, $i);
        }
        Cache::flush();
        DB::flushQueryLog();
        $insights->topNews('week');
        $this->assertSame($before, count(DB::getQueryLog()));
    }

    public function test_sparkline_points(): void
    {
        $this->assertSame('', Sparkline::points([5]));
        $this->assertSame('0,26 100,2', Sparkline::points([0, 10]));
    }
}
