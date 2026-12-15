<?php

namespace Tests\Feature\Site;

use App\Enums\NewsStatus;
use App\Models\Category;
use App\Models\Feature;
use App\Models\News;
use App\Models\PriceHistory;
use App\Models\PriceItem;
use App\Models\Tag;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Morilog\Jalali\Jalalian;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** صفحه‌های فهرستی: دسته، برچسب، نویسنده، جستجو و آرشیو */
class ListingPagesTest extends TestCase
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
        $this->author = User::factory()->create(['username' => 'writer1']);
    }

    /** @param array<string, mixed> $overrides */
    private function published(array $overrides = []): News
    {
        $news = $this->makeNews($this->author, NewsStatus::Draft, $overrides + ['published_at' => now()->subHour()]);
        $news->status = NewsStatus::Published;
        $news->save();

        return $news;
    }

    private function slug(Category $category): string
    {
        return (string) $category->getTranslation('slug', 'fa');
    }

    public function test_category_lists_own_and_child_news_with_pagination(): void
    {
        $parent = $this->makeCategory('والد');
        $child = $this->makeCategory('فرزند', $parent->id);
        $other = $this->makeCategory('دیگر');
        foreach (range(1, 13) as $i) {
            $this->published(['category_id' => $parent->id, 'published_at' => now()->subMinutes($i)]);
        }
        $this->published(['category_id' => $child->id, 'published_at' => now()->subDay()]);
        $this->published(['category_id' => $other->id]);
        Cache::flush();

        $this->get('/category/'.$this->slug($parent))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('site/listing')
            ->where('kind', 'category')
            ->has('items', 12)
            ->where('pagination.total', 14)
            ->where('pagination.last', 2)
            ->where('pagination.next', '/category/'.$this->slug($parent).'?page=2')
            ->where('subcategories.0.name', 'فرزند'));

        $this->get('/category/'.$this->slug($parent).'?page=2')->assertInertia(fn (Assert $page) => $page->has('items', 2));
    }

    public function test_hidden_or_unknown_category_is_not_found(): void
    {
        $hidden = $this->makeCategory('پنهان', null, false);

        $this->get('/category/'.$this->slug($hidden))->assertNotFound();
        $this->get('/category/does-not-exist')->assertNotFound();
    }

    public function test_economy_category_shows_price_table_only_when_feature_is_on(): void
    {
        $economy = Category::query()->where('slug_fa', 'اقتصاد')->firstOrFail();
        $item = PriceItem::query()->where('show_in_table', true)->firstOrFail();
        PriceHistory::create(['price_item_id' => $item->id, 'price' => '1000', 'change_percent' => '1.50', 'source' => 'manual', 'recorded_at' => now()]);
        Cache::flush();

        $this->get('/category/'.rawurlencode('اقتصاد'))->assertInertia(fn (Assert $page) => $page
            ->where('price_table.0.price', '۱٬۰۰۰')
            ->where('price_table.0.direction', 'up'));

        $other = $this->makeCategory('غیراقتصاد');
        $this->get('/category/'.$this->slug($other))->assertInertia(fn (Assert $page) => $page->has('price_table', 0));

        $feature = Feature::query()->where('key', 'price_table_economy')->firstOrFail();
        $feature->is_enabled = false;
        $feature->save();
        Cache::flush();
        $this->get('/category/'.rawurlencode('اقتصاد'))->assertInertia(fn (Assert $page) => $page->has('price_table', 0));
        $this->assertNotNull($economy);
    }

    public function test_tag_page_lists_tagged_news_only(): void
    {
        $tag = Tag::create(['name' => ['fa' => 'ویژه'], 'slug' => 'vizhe']);
        $tagged = $this->published();
        $tagged->tags()->attach($tag->id);
        $this->published();
        Cache::flush();

        $this->get('/tag/vizhe')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('heading', 'ویژه')
            ->has('items', 1)
            ->where('items.0.id', $tagged->id));

        $this->get('/tag/none')->assertNotFound();
    }

    public function test_author_page_needs_username_active_user_and_published_news(): void
    {
        $news = $this->published();

        $this->get('/author/writer1')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('heading', $this->author->name)
            ->where('items.0.id', $news->id));

        $this->get('/author/nobody')->assertNotFound();

        // کارمندی که خبر منتشرشده ندارد پیدا نمی‌شود (فهرست کارمندان لو نمی‌رود)
        User::factory()->create(['username' => 'silent']);
        $this->get('/author/silent')->assertNotFound();

        $this->author->is_active = false;
        $this->author->save();
        Cache::flush();
        $this->get('/author/writer1')->assertNotFound();
    }

    public function test_search_finds_published_news_by_title_and_hides_the_rest(): void
    {
        $this->published(['title' => ['fa' => 'گزارش ویژه‌ی زلزله', 'en' => 'Quake report']]);
        $this->makeNews($this->author, NewsStatus::Draft, ['title' => ['fa' => 'پیش‌نویس زلزله', 'en' => 'Draft quake']]);
        $this->published(['title' => ['fa' => 'خبر دیگر', 'en' => 'Other']]);

        $this->get('/search?q='.rawurlencode('زلزله'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('kind', 'search')
            ->has('items', 1)
            ->where('items.0.title', 'گزارش ویژه‌ی زلزله'));

        // عبارت کوتاه یا خالی نتیجه نمی‌دهد
        $this->get('/search?q=ز')->assertInertia(fn (Assert $page) => $page->has('items', 0));
        $this->get('/search')->assertInertia(fn (Assert $page) => $page->has('items', 0));
    }

    public function test_archive_lists_news_of_the_chosen_jalali_day(): void
    {
        $today = $this->published(['published_at' => now()->startOfDay()->addHours(2)]);
        $this->published(['published_at' => now()->subDays(3)]);

        $date = Jalalian::fromCarbon(Carbon::instance(now()))->format('Y-m-d');
        $this->get('/archive?date='.$date)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('kind', 'archive')
            ->where('archive.year', Jalalian::fromCarbon(Carbon::instance(now()))->getYear())
            ->has('items', 1)
            ->where('items.0.id', $today->id));

        // تاریخ نامعتبر یا آینده به امروز برمی‌گردد
        $this->get('/archive?date=abc')->assertInertia(fn (Assert $page) => $page->has('items', 1));
        $this->get('/archive?date=9999-01-01')->assertInertia(fn (Assert $page) => $page->has('items', 1));

        $past = Jalalian::fromCarbon(Carbon::instance(now()->subDays(3)))->format('Y-m-d');
        $this->get('/archive?date='.$past)->assertInertia(fn (Assert $page) => $page->has('items', 1)->where('items.0.id', fn (int $id): bool => $id !== $today->id));
    }

    public function test_archive_marks_jalali_leap_years_for_the_date_picker(): void
    {
        $this->get('/archive?date=1403-12-29')->assertInertia(fn (Assert $page) => $page->where('archive.leap_year', true));
        $this->get('/archive?date=1404-12-29')->assertInertia(fn (Assert $page) => $page->where('archive.leap_year', false));
    }
}
