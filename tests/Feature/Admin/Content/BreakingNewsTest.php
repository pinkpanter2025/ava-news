<?php

namespace Tests\Feature\Admin\Content;

use App\Enums\NewsStatus;
use App\Filament\Resources\BreakingNews\BreakingNewsResource;
use App\Filament\Resources\BreakingNews\Pages\ListBreakingNews;
use App\Models\News;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Cache\SiteCache;
use App\Services\News\BreakingNewsService;
use App\Services\SettingService;
use App\Support\PersianFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** صفحه خبر فوری: فهرست فعال‌ها، زمان باقی‌مانده، تمدید، پایان و ساعت پیش‌فرض */
class BreakingNewsTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        // زمان ثابت تا «ساعت و دقیقه مانده» دقیق قابل سنجش باشد
        $this->travelTo(now()->startOfMinute());
    }

    private function makeBreaking(User $author, ?\DateTimeInterface $until = null, NewsStatus $status = NewsStatus::Published): News
    {
        $news = $this->makeNews($author, $status, ['is_breaking' => true, 'published_at' => now()->subHour()]);

        if ($until !== null) {
            // مهلت دلخواه؛ is_breaking تغییر نمی‌کند پس observer مهلت را دست نمی‌زند
            $news->breaking_until = $until;
            $news->save();
        }

        return $news->fresh() ?? $news;
    }

    public function test_only_editors_and_above_can_open_the_page(): void
    {
        $this->actingAs($this->makePanelUser('reporter'), 'admin');
        $this->assertFalse(BreakingNewsResource::canAccess());
        $this->get(BreakingNewsResource::getUrl())->assertForbidden();

        foreach (['editor', 'chief_editor', 'super_admin'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin');
            $this->assertTrue(BreakingNewsResource::canAccess(), $role);
            $this->get(BreakingNewsResource::getUrl())->assertOk();
        }
    }

    public function test_list_shows_only_active_breaking_news_with_remaining_time(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $active = $this->makeBreaking($editor, now()->addHours(2)->addMinutes(10));
        $expired = $this->makeBreaking($editor, now()->subMinute());
        $normal = $this->makeNews($editor, NewsStatus::Published, ['published_at' => now()->subHour()]);

        Livewire::test(ListBreakingNews::class)
            ->assertCanSeeTableRecords([$active])
            ->assertCanNotSeeTableRecords([$expired, $normal])
            ->assertTableColumnStateSet('remaining', '۲ ساعت و ۱۰ دقیقه مانده', $active);
    }

    public function test_remaining_time_formatting(): void
    {
        $from = now();

        $this->assertSame('۲ ساعت و ۱۰ دقیقه مانده', PersianFormat::remaining($from->addMinutes(130), $from));
        $this->assertSame('۵ دقیقه مانده', PersianFormat::remaining($from->addMinutes(5), $from));
        $this->assertSame('۱ ساعت مانده', PersianFormat::remaining($from->addHour(), $from));
        $this->assertSame('۱ روز و ۳ ساعت مانده', PersianFormat::remaining($from->addHours(27), $from));
        $this->assertSame('کمتر از یک دقیقه مانده', PersianFormat::remaining($from->addSeconds(20), $from));
        $this->assertSame('منقضی شده', PersianFormat::remaining($from->subSecond(), $from));
    }

    public function test_extend_adds_hours_to_the_current_deadline(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        app(SettingService::class)->set('breaking_hours', 3);
        $news = $this->makeBreaking($editor, now()->addHour());
        $versionBefore = app(SiteCache::class)->version(SiteCache::GROUP_BREAKING);

        Livewire::test(ListBreakingNews::class)
            ->callTableAction('extend', $news)
            ->assertNotified('خبر فوری تمدید شد');

        // ۱ ساعت باقی‌مانده + ۳ ساعت تمدید = ۴ ساعت (زمان باقی‌مانده از بین نمی‌رود)
        $this->assertTrue($news->fresh()?->breaking_until?->equalTo(now()->addHours(4)) ?? false);
        $this->assertNotSame($versionBefore, app(SiteCache::class)->version(SiteCache::GROUP_BREAKING));
        // لاگ فعالیت خبر ثبت شده است
        $this->assertTrue(Activity::query()->where('subject_id', $news->id)->where('log_name', News::LOG_NAME)->where('event', 'updated')->exists());
    }

    public function test_extend_of_expired_deadline_starts_from_now(): void
    {
        $editor = $this->makePanelUser('editor');
        app(SettingService::class)->set('breaking_hours', 2);
        $news = $this->makeBreaking($editor, now()->subHours(5));

        app(BreakingNewsService::class)->extend($news, $editor);

        $this->assertTrue($news->fresh()?->breaking_until?->equalTo(now()->addHours(2)) ?? false);
    }

    public function test_end_turns_breaking_off_without_hiding_the_news(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeBreaking($editor, now()->addHours(2));
        $versionBefore = app(SiteCache::class)->version(SiteCache::GROUP_BREAKING);

        Livewire::test(ListBreakingNews::class)
            ->callTableAction('end', $news)
            ->assertNotified('فوری بودن خبر پایان یافت')
            ->assertCanNotSeeTableRecords([$news]);

        $fresh = $news->fresh();
        $this->assertFalse($fresh?->is_breaking);
        $this->assertNull($fresh?->breaking_until);
        $this->assertSame(NewsStatus::Published, $fresh?->status);
        $this->assertNotSame($versionBefore, app(SiteCache::class)->version(SiteCache::GROUP_BREAKING));
        // خبر حذف نشده و نسخه تاریخچه‌اش دست‌نخورده است
        $this->assertNull($fresh?->deleted_at);
    }

    public function test_hours_can_be_edited_with_validation_and_settings_cache_is_refreshed(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        app(SettingService::class)->set('breaking_hours', 6);
        // مقدار قبلی در کش تنظیمات خوانده شود تا پاک‌شدنش سنجیده شود
        $this->assertSame(6, setting('breaking_hours'));
        $versionBefore = app(SiteCache::class)->version(SiteCache::GROUP_BREAKING);

        foreach ([0, 73, 'abc', 1.5] as $invalid) {
            Livewire::test(ListBreakingNews::class)
                ->callAction('hours', ['hours' => $invalid])
                ->assertHasActionErrors(['hours']);
        }
        $this->assertSame(6, setting('breaking_hours'));

        Livewire::test(ListBreakingNews::class)
            ->callAction('hours', ['hours' => 12])
            ->assertHasNoActionErrors();

        $this->assertSame(12, setting('breaking_hours'));
        $this->assertNotSame($versionBefore, app(SiteCache::class)->version(SiteCache::GROUP_BREAKING));

        // خبر تازه فوری‌شده مهلت جدید را می‌گیرد
        $news = $this->makeNews($editor, NewsStatus::Published, ['is_breaking' => true, 'published_at' => now()->subHour()]);
        $this->assertTrue($news->fresh()?->breaking_until?->equalTo(now()->addHours(12)) ?? false);

        $this->assertTrue(Activity::query()->where('log_name', 'settings')->exists());
    }

    public function test_reporters_cannot_change_hours_or_extend_through_the_service(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $editor = $this->makePanelUser('editor');
        $news = $this->makeBreaking($editor, now()->addHour());
        $service = app(BreakingNewsService::class);

        foreach ([
            fn () => $service->setHours(10, $reporter),
            fn () => $service->extend($news, $reporter),
            fn () => $service->end($news, $reporter),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('خبرنگار نباید اجازه داشته باشد');
            } catch (AdminActionException) {
                // درست است
            }
        }

        $this->assertTrue($news->fresh()?->is_breaking ?? false);
    }

    public function test_site_scope_hides_expired_and_unpublished_breaking_news(): void
    {
        $editor = $this->makePanelUser('editor');
        $active = $this->makeBreaking($editor, now()->addHour());
        $expired = $this->makeBreaking($editor, now()->subMinute());
        $draft = $this->makeBreaking($editor, now()->addHour(), NewsStatus::Draft);

        $ids = News::query()->breakingActive()->pluck('id')->all();

        $this->assertSame([$active->id], $ids);
        $this->assertNotContains($expired->id, $ids);
        $this->assertNotContains($draft->id, $ids);
    }

    public function test_breaking_flag_change_refreshes_site_cache_but_plain_save_does_not(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Published, ['published_at' => now()->subHour()]);
        $cache = app(SiteCache::class);

        $before = $cache->version(SiteCache::GROUP_BREAKING);
        $news->forceFill(['is_breaking' => true])->save();
        $afterBreaking = $cache->version(SiteCache::GROUP_BREAKING);
        $this->assertNotSame($before, $afterBreaking);

        // تغییری که به خبر فوری ربطی ندارد، کش فوری را عوض نمی‌کند
        $news->forceFill(['views_count' => 5])->save();
        $this->assertSame($afterBreaking, $cache->version(SiteCache::GROUP_BREAKING));
    }
}
