<?php

namespace Tests\Feature\Site;

use App\Enums\NewsStatus;
use App\Models\Category;
use App\Models\Feature;
use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\PriceHistory;
use App\Models\PriceItem;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** قالب مشترک سایت: نوار فوری، نوار قیمت و منوها در خروجی Inertia */
class SiteShellTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->seed(DatabaseSeeder::class);
        Cache::flush();
        $this->author = User::factory()->create();
    }

    private function toggleFeature(string $key, bool $enabled): void
    {
        // از راه مدل (save) تا کش ویژگی‌ها پاک شود
        $feature = Feature::query()->where('key', $key)->firstOrFail();
        $feature->is_enabled = $enabled;
        $feature->save();
    }

    private function breakingNews(string $title, \DateTimeInterface $until, NewsStatus $status = NewsStatus::Published): void
    {
        $news = $this->makeNews($this->author, $status, [
            'title' => ['fa' => $title, 'en' => $title],
            'is_breaking' => true,
            'published_at' => now()->subHour(),
        ]);
        $news->breaking_until = $until;
        $news->save();
    }

    public function test_home_page_renders_with_the_shared_shell(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('site/home')
                ->has('site.menus.header')
                ->where('site.locale', 'fa')
                ->where('site.dir', 'rtl'));
    }

    public function test_breaking_bar_only_has_unexpired_published_items(): void
    {
        $this->breakingNews('فوری فعال', now()->addHour());
        $this->breakingNews('فوری منقضی', now()->subMinute());
        $this->breakingNews('فوری پیش‌نویس', now()->addHour(), NewsStatus::Draft);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->has('site.breaking', 1)
            ->where('site.breaking.0.title', 'فوری فعال')
            // لینک خبر نسبی است تا با هر دامنه‌ای کار کند
            ->where('site.breaking.0.url', fn (string $url): bool => str_starts_with($url, '/news/')));
    }

    public function test_breaking_bar_is_empty_when_feature_is_off(): void
    {
        $this->breakingNews('فوری فعال', now()->addHour());
        $this->toggleFeature('breaking_ticker', false);

        $this->get('/')->assertInertia(fn (Assert $page) => $page->has('site.breaking', 0));
    }

    public function test_price_bar_shows_latest_price_with_direction_and_persian_digits(): void
    {
        $item = PriceItem::query()->where('show_in_ticker', true)->orderBy('sort_order')->firstOrFail();
        PriceHistory::query()->where('price_item_id', $item->id)->delete();
        PriceHistory::create(['price_item_id' => $item->id, 'price' => '68000', 'change_percent' => '0.50', 'source' => 'manual', 'recorded_at' => now()->subHour()]);
        PriceHistory::create(['price_item_id' => $item->id, 'price' => '68450', 'change_percent' => '0.80', 'source' => 'manual', 'recorded_at' => now()]);
        Cache::flush();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('site.prices.0.price', '۶۸٬۴۵۰')
            ->where('site.prices.0.change', '۰٫۸٪')
            ->where('site.prices.0.direction', 'up'));
    }

    public function test_price_bar_is_empty_when_feature_is_off(): void
    {
        $this->toggleFeature('price_ticker', false);

        $this->get('/')->assertInertia(fn (Assert $page) => $page->has('site.prices', 0));
    }

    public function test_header_menu_is_two_levels_and_hides_inactive_and_deleted_targets(): void
    {
        $menu = Menu::query()->where('location', 'header')->firstOrFail();
        $category = $this->makeCategory('اقتصاد ویژه');
        $parent = MenuItem::create([
            'menu_id' => $menu->id,
            'title' => ['fa' => 'والد آزمایشی'],
            'url' => '/archive',
            'sort_order' => 90,
        ]);
        MenuItem::create(['menu_id' => $menu->id, 'parent_id' => $parent->id, 'title' => ['fa' => 'زیرمنوی دسته'], 'linkable_type' => Category::class, 'linkable_id' => $category->id, 'sort_order' => 1]);
        MenuItem::create(['menu_id' => $menu->id, 'parent_id' => $parent->id, 'title' => ['fa' => 'زیرمنوی غیرفعال'], 'url' => '/multimedia', 'sort_order' => 2, 'is_active' => false]);
        Cache::flush();

        $this->get('/')->assertInertia(function (Assert $page) {
            $header = collect($page->toArray()['props']['site']['menus']['header']);
            $node = $header->firstWhere('title', 'والد آزمایشی');

            $this->assertNotNull($node);
            $this->assertCount(1, $node['children']);
            $this->assertSame('زیرمنوی دسته', $node['children'][0]['title']);
            $this->assertSame('/category/dasteh-'.($this->categorySequence()), $node['children'][0]['url']);
        });

        // حذف نرم دسته، آیتم را از منو برمی‌دارد
        $category->delete();
        Cache::flush();

        $this->get('/')->assertInertia(function (Assert $page) {
            $node = collect($page->toArray()['props']['site']['menus']['header'])->firstWhere('title', 'والد آزمایشی');
            $this->assertCount(0, $node['children']);
        });
    }

    public function test_breaking_news_and_menu_hide_child_categories_with_inactive_parents(): void
    {
        $parent = $this->makeCategory('والد غیرفعال', null, false);
        $child = $this->makeCategory('فرزند فعال', $parent->id);
        $this->makeNews($this->author, NewsStatus::Published, [
            'category_id' => $child->id,
            'is_breaking' => true,
            'published_at' => now()->subHour(),
        ]);

        $menu = Menu::query()->where('location', 'header')->firstOrFail();
        MenuItem::create([
            'menu_id' => $menu->id,
            'title' => ['fa' => 'زیردسته‌ی پنهان'],
            'linkable_type' => Category::class,
            'linkable_id' => $child->id,
            'sort_order' => 90,
        ]);
        Cache::flush();

        $this->get('/')->assertInertia(function (Assert $page): void {
            $props = $page->toArray()['props'];
            $this->assertSame([], $props['site']['breaking']);
            $this->assertNotContains('/category/'.rawurlencode('فرزند فعال'), array_column($props['site']['menus']['header'], 'url'));
        });
    }

    public function test_shell_queries_do_not_grow_with_menu_size(): void
    {
        $menu = Menu::query()->where('location', 'header')->firstOrFail();
        $this->get('/'); // گرم کردن
        Cache::flush();

        DB::enableQueryLog();
        $this->get('/')->assertOk();
        $before = count(DB::getQueryLog());

        foreach (range(1, 8) as $i) {
            MenuItem::create(['menu_id' => $menu->id, 'title' => ['fa' => "آیتم {$i}"], 'url' => "/x{$i}", 'sort_order' => 100 + $i]);
        }
        Cache::flush();
        DB::flushQueryLog();
        $this->get('/')->assertOk();

        // بدون N+1: افزودن آیتم، تعداد کوئری‌ها را زیاد نمی‌کند
        $this->assertSame($before, count(DB::getQueryLog()));
    }

    public function test_dark_mode_and_social_links_follow_features(): void
    {
        $this->toggleFeature('dark_mode', false);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('features.dark_mode', false)
            ->has('settings.social_links'));
    }

    /** شماره‌ی دسته‌ی ساخته‌شده در آخرین makeCategory (نامک «dasteh-N») */
    private function categorySequence(): int
    {
        return (int) preg_replace('/\D/', '', (string) Category::query()->latest('id')->firstOrFail()->getTranslation('slug', 'fa'));
    }
}
