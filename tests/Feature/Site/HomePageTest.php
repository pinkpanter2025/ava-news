<?php

namespace Tests\Feature\Site;

use App\Enums\CategoryHomeStyle;
use App\Enums\NewsStatus;
use App\Models\Feature;
use App\Models\News;
use App\Models\PageVisit;
use App\Models\User;
use Carbon\CarbonInterface;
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

    /** ثبت چند بازدید خام برای یک خبر در زمان مشخص */
    private function visits(News $news, int $count, CarbonInterface $at): void
    {
        for ($i = 0; $i < $count; $i++) {
            PageVisit::create([
                'visitable_type' => News::class,
                'visitable_id' => $news->id,
                'path' => '/news/'.$news->id,
                'visitor_hash' => 'h'.$news->id.'-'.$i.'-'.$at->timestamp,
                'visited_at' => $at,
            ]);
        }
    }

    public function test_hottest_uses_24h_visits_and_most_viewed_uses_7_days_without_duplicates_and_follow_features(): void
    {
        $category = $this->makeCategory('آمار');
        $todayStar = $this->published(['category_id' => $category->id]);
        $todaySmall = $this->published(['category_id' => $category->id]);
        $weekStar = $this->published(['category_id' => $category->id]);
        $weekSmall = $this->published(['category_id' => $category->id]);
        $ancient = $this->published(['category_id' => $category->id]);
        // شمارنده‌ی کل عمداً وارونه است تا ثابت شود فهرست‌ها از روی بازدیدهای همان بازه ساخته می‌شوند
        $weekStar->forceFill(['views_count' => 1])->save();
        $todayStar->forceFill(['views_count' => 9999])->save();

        $this->visits($todayStar, 6, now()->subHours(2));
        $this->visits($todaySmall, 3, now()->subHours(5));
        // خبر داغ امروز در ۷ روز بازدید بیشتری هم دارد؛ ولی فقط در «داغ‌ترین» می‌آید
        $this->visits($todayStar, 20, now()->subDays(3));
        $this->visits($weekStar, 10, now()->subDays(2));
        $this->visits($weekSmall, 4, now()->subDays(4));
        $this->visits($ancient, 50, now()->subDays(10));
        Cache::flush();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->has('hottest', 2)
            ->where('hottest.0.id', $todayStar->id)
            ->where('hottest.1.id', $todaySmall->id)
            ->has('most_viewed', 2)
            ->where('most_viewed.0.id', $weekStar->id)
            ->where('most_viewed.1.id', $weekSmall->id));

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
        // آخرین اخبار فقط ۴ تاست؛ «پربازدید» (۵ روز قبل) باید در فهرست آخرین‌ها نباشد تا پر‌کننده شود
        foreach (range(1, 12) as $i) {
            $this->published(['category_id' => $category->id, 'published_at' => now()->subMinutes($i)]);
        }
        Cache::flush();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->has('selected', 4)
            // تیک‌خورده‌ها جدیدترین اول، سپس پر‌کننده
            ->where('selected.0.id', $new->id)
            ->where('selected.1.id', $old->id)
            ->where('selected.2.id', $popular->id));

        // تیک‌خورده‌ها و پربازدید قبل از بقیه‌ی خبرهای بی‌بازدید می‌آیند؛ سقف گزیده ۴ است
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
            // یک خبر برتر + بقیه‌ی خبرها (تا ۷ خبر برای سبک‌های فهرست؛ هر سبک فقط به اندازه‌ی خودش نشان می‌دهد)
            $this->assertCount(5, $block['items']);
            $this->assertContains($block['style'], array_column(CategoryHomeStyle::cases(), 'value'));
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
        // بخش‌های صفحه (اسلایدر، آخرین، پربازدید، چندرسانه‌ای، …) با اولین خبرها یکی‌یکی پر می‌شوند و هر بخشِ تازه‌پرشده کوئری تصویر و دسته می‌خواهد؛
        // پس اول به اشباع می‌رسیم و بعد می‌سنجیم که خبر بیشتر کوئری بیشتر نمی‌خواهد
        foreach (range(1, 12) as $i) {
            $this->published(['category_id' => $category->id, 'views_count' => 100 + $i, 'published_at' => now()->subMinutes(30 + $i)], slider: true);
        }
        $this->get('/');
        Cache::flush();

        DB::enableQueryLog();
        $this->get('/')->assertOk();
        $before = count(DB::getQueryLog());

        foreach (range(1, 8) as $i) {
            // زمان انتشار متفاوت: با زمان برابر، ترتیب خبرها به نقشه‌ی اجرای MySQL بستگی دارد و بخش‌های صفحه جابه‌جا می‌شوند
            $this->published(['category_id' => $category->id, 'views_count' => $i, 'published_at' => now()->subMinutes($i + 1)], slider: true);
        }
        Cache::flush();
        DB::flushQueryLog();
        $this->get('/')->assertOk();

        // بدون N+1: هشت خبر تازه (هر کدام با تصویر و دسته) یک کوئری هم اضافه نمی‌کند
        $this->assertSame($before, count(DB::getQueryLog()));
    }

    public function test_multimedia_is_mixed_two_videos_one_podcast_one_infographic_and_fills_when_a_type_is_missing(): void
    {
        $category = $this->makeCategory('ترکیبی');
        $videos = [];
        foreach (range(1, 3) as $i) {
            $videos[] = $this->published(['category_id' => $category->id, 'type' => 'video', 'published_at' => now()->subHours($i)]);
        }
        $podcast = $this->published(['category_id' => $category->id, 'type' => 'podcast', 'published_at' => now()->subHours(10)]);
        $infographic = $this->published(['category_id' => $category->id, 'type' => 'infographic', 'published_at' => now()->subHours(20)]);
        Cache::flush();

        $this->get('/')->assertInertia(function (Assert $page) use ($videos, $podcast, $infographic): void {
            $ids = array_column($page->toArray()['props']['multimedia'], 'id');
            // جدیدترین ۲ ویدیو، پادکست و اینفوگرافی؛ ویدیوی سوم نه
            $this->assertEqualsCanonicalizing([$videos[0]->id, $videos[1]->id, $podcast->id, $infographic->id], $ids);
            // جدیدترین اول
            $this->assertSame([$videos[0]->id, $videos[1]->id, $podcast->id, $infographic->id], $ids);
        });

        // اینفوگرافی و پادکست نیست: با ویدیوهای بعدی پر می‌شود
        $podcast->forceFill(['type' => 'video'])->save();
        $infographic->forceFill(['type' => 'video'])->save();
        Cache::flush();

        $this->get('/')->assertInertia(fn (Assert $page) => $page->has('multimedia', 4));
    }
}
