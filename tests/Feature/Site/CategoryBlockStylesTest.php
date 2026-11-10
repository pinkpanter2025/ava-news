<?php

namespace Tests\Feature\Site;

use App\Enums\CategoryHomeStyle;
use App\Enums\NewsStatus;
use App\Models\Category;
use App\Models\User;
use App\Services\Categories\CategoryService;
use App\Services\Site\CategoryBlockStyles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** سبک نمایش بلوک دسته‌ها: انتخاب مدیر، چرخش خودکار بدون تکرار پشت‌سرهم و ذخیره از سرویس دسته */
class CategoryBlockStylesTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    /** خبر منتشرشده در دسته (مثل HomePageTest: اول پیش‌نویس، بعد منتشر) */
    private function publish(User $author, Category $category): void
    {
        $news = $this->makeNews($author, NewsStatus::Draft, ['category_id' => $category->id, 'published_at' => now()->subHour()]);
        $news->status = NewsStatus::Published;
        $news->save();
    }

    public function test_there_are_at_least_four_styles_with_persian_labels(): void
    {
        $this->assertGreaterThanOrEqual(4, count(CategoryHomeStyle::cases()));
        foreach (CategoryHomeStyle::options() as $label) {
            $this->assertNotSame('', $label);
        }
    }

    public function test_auto_styles_alternate_between_exactly_two_styles_in_order(): void
    {
        $styles = (new CategoryBlockStyles)->assign(array_fill(0, 6, null));

        // سیاست (خبر شاخص + فهرست)، اقتصاد (سبک قبلی خودش: خبر بزرگ + دو کارت بلند)، بین‌الملل مثل سیاست و به همین ترتیب
        $this->assertSame([
            CategoryHomeStyle::FeaturedList, CategoryHomeStyle::HeroCards,
            CategoryHomeStyle::FeaturedList, CategoryHomeStyle::HeroCards,
            CategoryHomeStyle::FeaturedList, CategoryHomeStyle::HeroCards,
        ], $styles);
    }

    public function test_manager_choice_wins_and_auto_block_never_matches_its_neighbours(): void
    {
        $assigner = new CategoryBlockStyles;
        $explicit = [null, CategoryHomeStyle::Mosaic, null, CategoryHomeStyle::FeaturedList, null];

        $styles = $assigner->assign($explicit);

        $this->assertSame(CategoryHomeStyle::Mosaic, $styles[1]);
        $this->assertSame(CategoryHomeStyle::FeaturedList, $styles[3]);
        // بلوک ۲ نوبتش سبک ۱ است ولی بلوک بعدی دستی همان سبک است؛ پس سبک دیگر می‌گیرد
        $this->assertSame(CategoryHomeStyle::HeroCards, $styles[2]);
        foreach ([0, 2, 4] as $i) {
            $this->assertContains($styles[$i], CategoryBlockStyles::AUTO_CYCLE);
            $this->assertNotSame($styles[$i], $styles[$i - 1] ?? null);
            $this->assertNotSame($styles[$i], $styles[$i + 1] ?? null);
        }
    }

    public function test_home_page_blocks_carry_the_style_and_manager_choice_wins(): void
    {
        $this->setUpNews();
        $author = User::factory()->create();
        $service = app(CategoryService::class);
        $first = $service->create(['name' => ['fa' => 'اول'], 'home_style' => CategoryHomeStyle::Mosaic->value]);
        $second = $service->create(['name' => ['fa' => 'دوم']]);
        $third = $service->create(['name' => ['fa' => 'سوم'], 'home_style' => 'not-a-style']);

        foreach ([$first, $second, $third] as $category) {
            $this->publish($author, $category);
        }
        Cache::flush();

        $this->get('/')->assertInertia(function (Assert $page): void {
            $blocks = collect($page->toArray()['props']['category_blocks'])->keyBy('name');

            $this->assertSame('mosaic', $blocks['اول']['style']);
            $this->assertNotSame($blocks['اول']['style'], $blocks['دوم']['style']);
            $this->assertNotSame($blocks['دوم']['style'], $blocks['سوم']['style']);
            $this->assertContains($blocks['سوم']['style'], CategoryHomeStyle::options() === [] ? [] : array_keys(CategoryHomeStyle::options()));
        });

        // ناشناخته ذخیره نمی‌شود (خودکار)
        $this->assertNull(Category::query()->findOrFail($third->id)->home_style);
    }

    public function test_changing_the_style_updates_the_home_page_cache(): void
    {
        $this->setUpNews();
        $author = User::factory()->create();
        $category = app(CategoryService::class)->create(['name' => ['fa' => 'کش']]);
        $this->publish($author, $category);
        Cache::flush();

        $this->get('/')->assertOk();
        app(CategoryService::class)->update($category, ['name' => ['fa' => 'کش'], 'home_style' => CategoryHomeStyle::ListColumns->value]);

        $this->get('/')->assertInertia(function (Assert $page): void {
            $block = collect($page->toArray()['props']['category_blocks'])->firstWhere('name', 'کش');
            $this->assertSame('list_columns', $block['style']);
        });
    }
}
