<?php

namespace Tests\Feature\Admin\Content;

use App\Enums\NewsStatus;
use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Models\SliderItem;
use App\Models\Tag;
use App\Services\Cache\SiteCache;
use App\Services\News\NewsWorkflow;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** کش سایت: هر تغییر مرتبط، کلید نسخه‌ی گروه خودش را عوض می‌کند (و گروه‌های بی‌ربط را نه) */
class SiteCacheTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private SiteCache $cache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->cache = app(SiteCache::class);
    }

    /**
     * نسخه‌ی همه گروه‌ها پیش از اجرای تغییر و پس از آن را مقایسه می‌کند.
     *
     * @param  list<string>  $expectedChanged  گروه‌هایی که باید عوض شوند
     */
    private function assertChanges(array $expectedChanged, callable $change): void
    {
        $groups = SiteCache::GROUPS;
        $before = array_combine($groups, array_map(fn (string $group): string => $this->cache->version($group), $groups));

        $change();

        foreach ($groups as $group) {
            $changed = $this->cache->version($group) !== $before[$group];
            $this->assertSame(in_array($group, $expectedChanged, true), $changed, "گروه {$group}");
        }
    }

    public function test_remember_keeps_value_until_the_group_is_forgotten(): void
    {
        $calls = 0;
        $compute = function () use (&$calls): int {
            return ++$calls;
        };

        $this->assertSame(1, $this->cache->remember(SiteCache::GROUP_CATEGORIES, 'tree', 60, $compute));
        $this->assertSame(1, $this->cache->remember(SiteCache::GROUP_CATEGORIES, 'tree', 60, $compute));

        // گروه دیگر مستقل است
        $this->cache->forgetSlider();
        $this->assertSame(1, $this->cache->remember(SiteCache::GROUP_CATEGORIES, 'tree', 60, $compute));

        $this->cache->forgetCategories();
        $this->assertSame(2, $this->cache->remember(SiteCache::GROUP_CATEGORIES, 'tree', 60, $compute));
    }

    public function test_forget_news_with_id_also_bumps_the_single_news_version(): void
    {
        $single = $this->cache->version('news.5');

        $this->cache->forgetNews(5);

        $this->assertNotSame($single, $this->cache->version('news.5'));
    }

    public function test_forget_all_bumps_every_group(): void
    {
        $this->assertChanges(SiteCache::GROUPS, fn () => $this->cache->forgetAll());
    }

    public function test_category_changes_bump_only_the_categories_group(): void
    {
        $category = $this->makeCategory('اول');
        $other = $this->makeCategory('دوم');

        $this->assertChanges([SiteCache::GROUP_CATEGORIES], fn () => $this->makeCategory('سوم'));
        $this->assertChanges([SiteCache::GROUP_CATEGORIES], fn () => $category->update(['is_active' => false]));
        $this->assertChanges([SiteCache::GROUP_CATEGORIES], fn () => $category->update(['name' => ['fa' => 'تغییر', 'en' => 'Changed']]));
        $this->assertChanges([SiteCache::GROUP_CATEGORIES], fn () => $other->delete());
        $this->assertChanges([SiteCache::GROUP_CATEGORIES], fn () => $other->restore());
    }

    public function test_drag_and_drop_reorder_of_categories_bumps_the_cache(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $a = $this->makeCategory('الف');
        $b = $this->makeCategory('ب');

        // Filament ترتیب را با کوئری گروهی (بدون رویداد مدل) می‌نویسد؛ فراخوانی صریح لازم است
        $this->assertChanges([SiteCache::GROUP_CATEGORIES], fn () => Livewire::test(ManageCategories::class)->call('reorderTable', [$b->id, $a->id]));
    }

    public function test_tag_changes_bump_tags_and_news_groups(): void
    {
        $tag = Tag::create(['name' => ['fa' => 'تگ'], 'slug' => 'tag']);
        $other = Tag::create(['name' => ['fa' => 'تگ دو'], 'slug' => 'tag-2']);

        $expected = [SiteCache::GROUP_TAGS, SiteCache::GROUP_NEWS];
        $this->assertChanges($expected, fn () => $tag->update(['name' => ['fa' => 'تغییر']]));
        $this->assertChanges($expected, fn () => $other->delete());
    }

    public function test_slider_changes_bump_only_the_slider_group(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Published, ['published_at' => now()->subHour()]);
        $item = null;

        $this->assertChanges([SiteCache::GROUP_SLIDER], function () use ($news, &$item): void {
            $item = SliderItem::create(['news_id' => $news->id, 'sort_order' => 1]);
        });
        $this->assertChanges([SiteCache::GROUP_SLIDER], fn () => $item?->update(['active_until' => now()->addDay()]));
        $this->assertChanges([SiteCache::GROUP_SLIDER], fn () => $item?->delete());
    }

    public function test_slider_count_and_breaking_hours_settings_bump_their_groups(): void
    {
        $settings = app(SettingService::class);

        $this->assertChanges([SiteCache::GROUP_SLIDER], fn () => $settings->set('slider_count', 7));
        $this->assertChanges([SiteCache::GROUP_BREAKING], fn () => $settings->set('breaking_hours', 9));
        // تنظیم بی‌ربط کش سایت را دست نمی‌زند
        $this->assertChanges([], fn () => $settings->set('site_tagline', ['fa' => 'x', 'en' => 'y']));
    }

    public function test_publishing_and_deleting_news_bump_news_slider_and_breaking(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Pending);

        $all = [SiteCache::GROUP_NEWS, SiteCache::GROUP_SLIDER, SiteCache::GROUP_BREAKING];
        $this->assertChanges($all, fn () => app(NewsWorkflow::class)->publish($news, $editor));
        // لغو انتشار (بازگشت به رد شدن) هم همه را تازه می‌کند
        $this->assertChanges($all, fn () => app(NewsWorkflow::class)->reject($news->fresh() ?? $news, $editor, 'دلیل'));
        $this->assertChanges($all, fn () => $news->fresh()?->delete());
    }

    public function test_unrelated_news_edit_only_bumps_the_news_group(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Draft);

        $this->assertChanges([SiteCache::GROUP_NEWS], fn () => $news->forceFill(['views_count' => 10])->save());
    }

    public function test_breaking_flag_change_bumps_breaking_group(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Published, ['published_at' => now()->subHour()]);

        $this->assertChanges([SiteCache::GROUP_NEWS, SiteCache::GROUP_BREAKING], fn () => $news->forceFill(['is_breaking' => true])->save());
    }
}
