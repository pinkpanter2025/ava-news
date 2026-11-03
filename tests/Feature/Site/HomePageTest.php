<?php

namespace Tests\Feature\Site;

use App\Enums\NewsStatus;
use App\Models\Feature;
use App\Models\News;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** صفحه اصلی: بخش‌ها، ویژگی‌ها، فیلتر انتشار/دسته و نبودن N+1 */
class HomePageTest extends TestCase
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

    /** @param array<string, mixed> $overrides */
    private function published(array $overrides = [], bool $slider = false): News
    {
        $news = $this->makeNews($this->author, NewsStatus::Draft, $overrides + ['published_at' => now()->subHour()]);
        $news->status = NewsStatus::Published;
        $news->show_in_slider = $slider;
        $news->save();

        return $news;
    }

    private function toggleFeature(string $key, bool $enabled): void
    {
        $feature = Feature::query()->where('key', $key)->firstOrFail();
        $feature->is_enabled = $enabled;
        $feature->save();
        Cache::flush();
    }

    public function test_latest_shows_only_published_news_in_visible_categories(): void
    {
        $visible = $this->makeCategory('نمایان');
        $hidden = $this->makeCategory('پنهان', null, false);
        $ok = $this->published(['category_id' => $visible->id]);
        $this->published(['category_id' => $hidden->id]);
        $this->makeNews($this->author, NewsStatus::Draft, ['category_id' => $visible->id]);
        $this->published(['category_id' => $visible->id, 'published_at' => now()->addDay()]);
        Cache::flush();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->has('latest', 1)
            ->where('latest.0.id', $ok->id)
            // لینک نسبی و تصویر دارد
            ->where('latest.0.url', fn (string $url): bool => str_starts_with($url, '/news/'.$ok->id.'/'))
            ->has('latest.0.image.src'));
    }

    public function test_slider_follows_feature_and_order(): void
    {
        $category = $this->makeCategory('ویژه');
        $first = $this->published(['category_id' => $category->id], slider: true);
        $second = $this->published(['category_id' => $category->id], slider: true);
        Cache::flush();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->has('slider', 2)
            ->where('slider.0.id', $first->id)
            ->where('slider.1.id', $second->id));

        $this->toggleFeature('home_slider', false);

        $this->get('/')->assertInertia(fn (Assert $page) => $page->has('slider', 0));
    }

    public function test_most_viewed_and_hottest_follow_features_and_views(): void
    {
        $category = $this->makeCategory('آمار');
        $low = $this->published(['category_id' => $category->id, 'views_count' => 5]);
        $high = $this->published(['category_id' => $category->id, 'views_count' => 500]);
        // قدیمی‌تر از ۴۸ ساعت: در «داغ‌ترین» نمی‌آید ولی در «پربازدیدترین» (۷ روز) می‌آید
        $old = $this->published(['category_id' => $category->id, 'views_count' => 900, 'published_at' => now()->subDays(3)]);
        Cache::flush();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('most_viewed.0.id', $old->id)
            ->where('most_viewed.1.id', $high->id)
            ->where('hottest.0.id', $high->id)
            ->where('hottest.1.id', $low->id)
            ->has('hottest', 2));

        $this->toggleFeature('most_viewed', false);
        $this->toggleFeature('hottest_news', false);

        $this->get('/')->assertInertia(fn (Assert $page) => $page->has('most_viewed', 0)->has('hottest', 0));
    }

    public function test_selected_shows_featured_news_first_then_fills_with_most_viewed(): void
    {
        $category = $this->makeCategory('گزیده');
        $old = $this->published(['category_id' => $category->id, 'published_at' => now()->subDays(2)]);
        $new = $this->published(['category_id' => $category->id, 'published_at' => now()->subHours(3)]);
        foreach ([$old, $new] as $news) {
            $news->is_featured = true;
            $news->save();
        }
        $popular = $this->published(['category_id' => $category->id, 'views_count' => 900, 'published_at' => now()->subDays(5)]);
        // خارج از پنجره‌ی ۳۰ روز نباید پر‌کننده شود
        $this->published(['category_id' => $category->id, 'views_count' => 5000, 'published_at' => now()->subDays(40)]);
        // آخرین اخبار صفحه فقط ۹ تاست؛ «پربازدید» باید در فهرست آخرین‌ها نباشد تا پر‌کننده شود
        foreach (range(1, 9) as $i) {
            $this->published(['category_id' => $category->id, 'published_at' => now()->subMinutes($i)]);
        }
        Cache::flush();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->has('selected', 3)
            // تیک‌خورده‌ها جدیدترین اول، سپس پر‌کننده
            ->where('selected.0.id', $new->id)
            ->where('selected.1.id', $old->id)
            ->where('selected.2.id', $popular->id));
    }

    public function test_category_blocks_and_multimedia(): void
    {
        $category = $this->makeCategory('بلوک');
        foreach (range(1, 5) as $i) {
            $this->published(['category_id' => $category->id, 'published_at' => now()->subMinutes($i)]);
        }
        $video = $this->published(['category_id' => $category->id, 'type' => 'video']);
        Cache::flush();

        $this->get('/')->assertInertia(function (Assert $page) use ($video) {
            $props = $page->toArray()['props'];
            $block = collect($props['category_blocks'])->firstWhere('name', 'بلوک');

            $this->assertNotNull($block);
            // یک خبر برتر + سه خبر فهرست
            $this->assertCount(3, $block['items']);
            $this->assertSame([$video->id], array_column($props['multimedia'], 'id'));
        });
    }

    public function test_newsletter_feature_flag_reaches_the_page(): void
    {
        $this->toggleFeature('newsletter', false);

        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('features.newsletter', false));
    }

    public function test_query_count_does_not_grow_with_news_count(): void
    {
        $category = $this->makeCategory('شمارش');
        $this->published(['category_id' => $category->id], slider: true);
        $this->get('/');
        Cache::flush();

        DB::enableQueryLog();
        $this->get('/')->assertOk();
        $before = count(DB::getQueryLog());

        foreach (range(1, 8) as $i) {
            $this->published(['category_id' => $category->id, 'views_count' => $i], slider: true);
        }
        Cache::flush();
        DB::flushQueryLog();
        $this->get('/')->assertOk();

        // بدون N+1: هشت خبر تازه (هر کدام با تصویر و دسته) یک کوئری هم اضافه نمی‌کند
        $this->assertSame($before, count(DB::getQueryLog()));
    }
}
