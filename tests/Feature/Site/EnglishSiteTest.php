<?php

namespace Tests\Feature\Site;

use App\Enums\NewsStatus;
use App\Models\News;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** نسخه‌ی انگلیسی زیر /en: فقط خبر en_enabled، جهت LTR، لینک‌های /en و hreflang */
class EnglishSiteTest extends TestCase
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
    private function published(array $overrides = []): News
    {
        $news = $this->makeNews($this->author, NewsStatus::Draft, $overrides + ['published_at' => now()->subHour()]);
        $news->status = NewsStatus::Published;
        $news->save();

        return $news;
    }

    public function test_english_home_is_ltr_and_lists_only_english_enabled_news(): void
    {
        $category = $this->makeCategory('جهان');
        $english = $this->published(['category_id' => $category->id, 'en_enabled' => true]);
        $persianOnly = $this->published(['category_id' => $category->id, 'en_enabled' => false]);
        Cache::flush();

        $this->get('/en')->assertOk()->assertSee('dir="ltr"', false)->assertInertia(fn (Assert $page) => $page
            ->component('site/home')
            ->where('site.locale', 'en')
            ->where('site.dir', 'ltr')
            ->has('latest', 1)
            ->where('latest.0.id', $english->id)
            ->where('latest.0.title', $english->getTranslation('title', 'en'))
            ->where('latest.0.url', fn (string $url): bool => str_starts_with($url, '/en/news/'.$english->id.'/')));

        $this->get('/')->assertSee('dir="rtl"', false)->assertInertia(fn (Assert $page) => $page
            ->where('site.locale', 'fa')
            ->has('latest', 2)
            ->where('latest.0.id', fn (int $id): bool => in_array($id, [$english->id, $persianOnly->id], true)));
    }

    public function test_english_article_page_requires_the_english_flag_and_redirects_wrong_slugs(): void
    {
        $english = $this->published(['en_enabled' => true]);
        $persianOnly = $this->published(['en_enabled' => false]);
        $slug = $english->getTranslation('slug', 'en');

        $this->get("/en/news/{$english->id}/{$slug}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('site/news/show')
            ->where('article.title', $english->getTranslation('title', 'en'))
            ->where('article.canonical', url("/en/news/{$english->id}/{$slug}")));

        $this->get("/en/news/{$english->id}/wrong")->assertRedirect("/en/news/{$english->id}/{$slug}")->assertStatus(301);
        $this->get("/en/news/{$persianOnly->id}/x")->assertNotFound();
        $this->get("/en/n/{$english->id}")->assertRedirect("/en/news/{$english->id}/{$slug}");
    }

    public function test_hreflang_alternates_are_given_only_when_both_versions_exist(): void
    {
        $english = $this->published(['en_enabled' => true]);
        $persianOnly = $this->published(['en_enabled' => false]);
        $faSlug = $english->getTranslation('slug', 'fa');
        $enSlug = $english->getTranslation('slug', 'en');

        $this->get("/news/{$english->id}/{$faSlug}")->assertInertia(fn (Assert $page) => $page
            ->where('alternates.fa', url("/news/{$english->id}/{$faSlug}"))
            ->where('alternates.en', url("/en/news/{$english->id}/{$enSlug}")));

        $this->get("/news/{$persianOnly->id}/".$persianOnly->getTranslation('slug', 'fa'))
            ->assertInertia(fn (Assert $page) => $page->where('alternates.en', null));

        $this->get('/en')->assertInertia(fn (Assert $page) => $page->where('alternates.fa', url('/'))->where('alternates.en', url('/en')));
    }

    public function test_english_listings_use_english_slugs_and_prefix(): void
    {
        $category = $this->makeCategory('اقتصاد');
        $news = $this->published(['category_id' => $category->id, 'en_enabled' => true]);
        $other = $this->published(['category_id' => $category->id, 'en_enabled' => false]);
        $slug = $category->getTranslation('slug', 'en');
        Cache::flush();

        $this->get("/en/category/{$slug}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('site/listing')
            ->where('site.locale', 'en')
            ->has('items', 1)
            ->where('items.0.id', $news->id)
            ->where('items.0.category.url', "/en/category/{$slug}"));

        $this->assertNotNull($other->id);
        $this->get('/en/multimedia')->assertOk()->assertInertia(fn (Assert $page) => $page->where('heading', 'Multimedia'));
        $this->get('/en/search?q=a')->assertOk();
    }

    public function test_english_archive_uses_the_gregorian_calendar(): void
    {
        $this->published(['en_enabled' => true, 'published_at' => now()->subHour()]);
        $today = now();

        $this->get('/en/archive?date='.$today->format('Y-m-d'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('kind', 'archive')
            ->where('archive.calendar', 'gregorian')
            ->where('archive.year', $today->year)
            ->where('archive.month', $today->month)
            ->where('archive.months.0', 'January')
            ->where('heading', $today->format('F j, Y')));

        // تاریخ نامعتبر یا آینده به امروز برمی‌گردد
        $this->get('/en/archive?date=2026-02-31')->assertInertia(fn (Assert $page) => $page->where('archive.year', $today->year));
        $this->get('/en/archive?date=9999-01-01')->assertInertia(fn (Assert $page) => $page->where('archive.year', $today->year));

        $this->get('/archive')->assertInertia(fn (Assert $page) => $page->where('archive.calendar', 'jalali'));
    }

    public function test_english_static_pages_contact_and_newsletter(): void
    {
        $this->get('/en/contact')->assertOk()->assertInertia(fn (Assert $page) => $page->where('site.locale', 'en'));
        $this->get('/en/newsletter')->assertOk();
        $this->get('/en/page/about-us')->assertInertia(fn (Assert $page) => $page
            ->component('site/page')
            ->where('canonical', url('/en/page/about-us'))
            ->where('alternates.en', url('/en/page/about-us')));
    }

    public function test_english_menu_links_all_resolve_under_en(): void
    {
        $menus = [];
        $this->get('/en')->assertInertia(function (Assert $page) use (&$menus): void {
            $menus = $page->toArray()['props']['site']['menus'];
        });

        $urls = [];
        foreach (['header', 'footer', 'footer_categories'] as $location) {
            foreach ($menus[$location] as $item) {
                $urls[] = $item['url'];
                foreach ($item['children'] ?? [] as $child) {
                    $urls[] = $child['url'];
                }
            }
        }

        $this->assertNotEmpty($urls);
        foreach (array_unique($urls) as $url) {
            $this->assertStringStartsWith('/en', $url);
            $this->assertNotSame(404, $this->get($url)->getStatusCode(), "لینک منوی انگلیسی به ۴۰۴ می‌رود: {$url}");
        }
    }

    public function test_unknown_english_path_gives_english_404(): void
    {
        $this->get('/en/no-such-page')->assertNotFound()->assertSee('site\/not-found', false)->assertSee('dir="ltr"', false);
    }

    public function test_english_forms_post_to_english_routes(): void
    {
        $news = $this->published(['en_enabled' => true]);

        $this->post('/en/newsletter/subscribe', ['email' => 'reader@example.com'])->assertRedirect();
        $this->assertDatabaseHas('newsletter_subscribers', ['email' => 'reader@example.com']);

        // نظر مهمان از مسیر انگلیسی ثبت می‌شود (کپچا در تست خاموش است) و منتظر تأیید می‌ماند
        $this->post("/en/news/{$news->id}/comments", ['name' => 'Ann', 'body' => 'Great article', 'website' => ''])->assertRedirect();
        $this->assertDatabaseHas('comments', ['news_id' => $news->id]);
    }
}
