<?php

namespace Tests\Feature\Site;

use App\Models\AdSlot;
use App\Models\Category;
use App\Models\News;
use App\Models\PageVisit;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoCleanupSeeder;
use Database\Seeders\DemoNewsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** داده‌ی نمونه‌ی توسعه: ساخت قابل تکرار، دو فهرست متفاوت صفحه اصلی، تبلیغ آزمایشی و پاک‌سازی دقیق */
class DemoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->seed(DatabaseSeeder::class);
        User::factory()->create();
        Cache::flush();
    }

    public function test_seeds_news_sections_visits_and_ads_and_is_repeatable(): void
    {
        $this->seed(DemoNewsSeeder::class);

        // ۲۰ خبر پایه + تکمیل بین‌الملل (۶) و چندرسانه‌ای (۴ ویدیو، ۲ پادکست، ۲ اینفوگرافی)
        $international = Category::query()->where('slug->fa', 'بین-الملل')->firstOrFail();
        $this->assertGreaterThanOrEqual(6, News::query()->published()->where('category_id', $international->id)->count());
        foreach (['video' => 4, 'podcast' => 2, 'infographic' => 2] as $type => $minimum) {
            $this->assertGreaterThanOrEqual($minimum, News::query()->published()->where('type', $type)->count(), $type);
        }
        $this->assertSame(0, News::query()->published()->whereNull('featured_media_id')->count());
        $this->assertGreaterThan(0, News::query()->where('en_enabled', true)->count());
        $this->assertGreaterThan(0, News::query()->where('is_featured', true)->count());
        $this->assertGreaterThan(5, DB::table('news')->distinct()->count('category_id') + 4);
        $this->assertSame(0, News::query()->published()->whereNull('featured_media_id')->count());

        $visits = PageVisit::query()->count();
        $this->assertGreaterThan(300, $visits);
        // شمارنده‌ی کل با بازدیدهای ثبت‌شده هماهنگ است
        $this->assertSame($visits, (int) DB::table('news')->sum('views_count'));
        $this->assertSame($visits, (int) DB::table('visit_daily_stats')->sum('views'));

        $this->assertSame(6, AdSlot::query()->where('is_active', true)->count());
        $this->assertSame('code', AdSlot::query()->where('key', 'home_sidebar')->firstOrFail()->type->value);

        // اجرای دوباره چیزی اضافه نمی‌کند
        $count = News::query()->published()->count();
        $this->assertGreaterThanOrEqual(20, $count);
        $this->seed(DemoNewsSeeder::class);
        $this->assertSame($count, News::query()->published()->count());
        $this->assertSame($visits, PageVisit::query()->count());
    }

    public function test_home_hottest_and_most_viewed_are_different_and_ads_render(): void
    {
        $this->seed(DemoNewsSeeder::class);

        $this->get('/')->assertInertia(function (Assert $page): void {
            $props = $page->toArray()['props'];
            $hot = array_column($props['hottest'], 'id');
            $week = array_column($props['most_viewed'], 'id');

            $this->assertCount(4, $hot);
            $this->assertCount(4, $week);
            $this->assertSame([], array_intersect($hot, $week));
            // فقط ستون کناری؛ جایگاه‌های میان‌محتوا در صفحه اصلی خاموش‌اند
            $this->assertSame('code', $props['ads']['home_sidebar']['type']);
            $this->assertSame('image', $props['ads']['home_sidebar_2']['type']);
            $this->assertArrayNotHasKey('home_top', $props['ads']);
        });
    }

    public function test_cleanup_removes_only_demo_data(): void
    {
        $real = News::create([
            'title' => ['fa' => 'خبر واقعی', 'en' => 'Real'], 'body' => ['fa' => 'x', 'en' => 'x'],
            'slug' => ['fa' => 'khabar-vaghei', 'en' => 'real'], 'status' => 'draft',
            'category_id' => DB::table('categories')->value('id'), 'author_id' => User::query()->value('id'),
        ]);
        $this->seed(DemoNewsSeeder::class);
        $realVisit = PageVisit::create(['visitable_type' => News::class, 'visitable_id' => $real->id, 'path' => '/x', 'visitor_hash' => 'real-visitor', 'visited_at' => now()]);

        $this->seed(DemoCleanupSeeder::class);

        $this->assertSame(1, News::query()->count());
        $this->assertDatabaseHas('news', ['id' => $real->id]);
        $this->assertSame([$realVisit->id], PageVisit::query()->pluck('id')->all());
        $this->assertSame(0, DB::table('visit_daily_stats')->count());
        $this->assertSame(0, AdSlot::query()->where('is_active', true)->count());
        $this->assertSame([], Storage::disk('public')->allFiles('ads/demo'));
    }

    public function test_seeder_refuses_to_run_in_production(): void
    {
        $this->assertTrue(DemoNewsSeeder::isAllowed());

        $this->app['env'] = 'production';

        $this->assertFalse(DemoNewsSeeder::isAllowed());
    }
}
