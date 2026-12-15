<?php

namespace Tests\Feature\Seo;

use App\Enums\NewsStatus;
use App\Filament\Resources\SeoOptimizer\Pages\ListSeoOptimizer;
use App\Models\Feature;
use App\Models\News;
use App\Models\Page;
use App\Models\Tag;
use App\Models\User;
use App\Services\Seo\PageMeta;
use App\Services\SettingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** متای سئو: الگوها، canonical، robots، Open Graph، hreflang، فید و noindex */
class PageMetaTest extends TestCase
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
        app(SettingService::class)->set('site_name', ['fa' => 'آوا نیوز', 'en' => 'Ava News']);
        app(SettingService::class)->set('site_tagline', ['fa' => 'خبر درست', 'en' => 'Right news']);
    }

    /** @param array<string, mixed> $overrides */
    private function published(array $overrides = []): News
    {
        $news = $this->makeNews($this->author, NewsStatus::Draft, $overrides + ['published_at' => now()->subHour()]);
        $news->status = NewsStatus::Published;
        $news->save();

        return $news;
    }

    public function test_article_meta_uses_template_canonical_og_and_article_times(): void
    {
        $news = $this->published(['lead' => ['fa' => 'لید خبر آزمایشی'], 'en_enabled' => true]);

        $this->get($news->publicPath())->assertInertia(fn (Assert $page) => $page
            ->where('seo.title', (string) $news->getTranslation('title', 'fa').' | آوا نیوز')
            ->where('seo.description', 'لید خبر آزمایشی')
            ->where('seo.canonical', url($news->publicPath()))
            ->where('seo.robots', 'index,follow,max-image-preview:large')
            ->where('seo.type', 'article')
            ->where('seo.site_name', 'آوا نیوز')
            ->where('seo.locale', 'fa_IR')
            ->where('seo.alternates.en', url('/en'.$news->publicPath('en')))
            ->where('seo.alternates.default', url($news->publicPath()))
            ->has('seo.image.url')
            ->has('seo.article.published')
            ->has('seo.article.modified')
            ->where('seo.feeds.0.href', url('/rss.xml')));
    }

    public function test_custom_seo_title_and_description_beat_the_template(): void
    {
        $news = $this->published(['seo_title' => ['fa' => 'عنوان سئوی اختصاصی'], 'seo_description' => ['fa' => 'توضیح سئوی اختصاصی']]);

        $this->get($news->publicPath())->assertInertia(fn (Assert $page) => $page
            ->where('seo.title', 'عنوان سئوی اختصاصی')
            ->where('seo.description', 'توضیح سئوی اختصاصی'));
    }

    public function test_english_article_has_english_meta_and_locale(): void
    {
        $news = $this->published(['en_enabled' => true, 'title' => ['fa' => 'تیتر', 'en' => 'English headline'], 'slug' => ['fa' => 'tytr', 'en' => 'english-headline']]);

        $this->get('/en'.$news->publicPath('en'))->assertInertia(fn (Assert $page) => $page
            ->where('seo.title', 'English headline | Ava News')
            ->where('seo.locale', 'en_US')
            ->where('seo.locale_alternate', 'fa_IR')
            ->where('seo.canonical', url('/en'.$news->publicPath('en')))
            ->where('seo.feeds.0.href', url('/en/rss.xml')));
    }

    public function test_home_meta_and_hreflang_in_both_languages(): void
    {
        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('seo.title', 'آوا نیوز | خبر درست')
            ->where('seo.canonical', url('/'))
            ->where('seo.alternates.fa', url('/'))
            ->where('seo.alternates.en', url('/en')));

        $this->get('/en')->assertInertia(fn (Assert $page) => $page
            ->where('seo.title', 'Ava News | Right news')
            ->where('seo.canonical', url('/en'))
            ->where('seo.alternates.en', url('/en')));
    }

    public function test_category_meta_has_default_description_feed_and_hreflang(): void
    {
        $news = $this->published();
        $category = $news->category;
        $category->slug = ['fa' => 'siyasi', 'en' => 'politics'];
        $category->save();
        Cache::flush();

        $this->get('/category/siyasi')->assertInertia(fn (Assert $page) => $page
            ->where('seo.title', (string) $category->getTranslation('name', 'fa').' | آوا نیوز')
            ->where('seo.description', 'آخرین اخبار، گزارش‌ها و تحلیل‌های '.$category->getTranslation('name', 'fa').' در آوا نیوز.')
            ->where('seo.alternates.en', url('/en/category/politics'))
            ->where('seo.feeds.1.href', url('/rss/category/siyasi.xml')));
    }

    public function test_pagination_gets_its_own_title_canonical_and_deep_pages_are_noindex(): void
    {
        $news = $this->published();
        $path = '/category/'.rawurlencode((string) $news->category->getTranslation('slug', 'fa'));

        $response = $this->get($path.'?page=2');
        $response->assertInertia(fn (Assert $page) => $page
            ->where('seo.canonical', url($path).'?page=2')
            ->where('seo.robots', 'index,follow,max-image-preview:large'));
        $this->assertStringContainsString(' - صفحه ۲', (string) $response->viewData('page')['props']['seo']['title']);

        $this->get($path.'?page=4')->assertInertia(fn (Assert $page) => $page->where('seo.robots', 'noindex,follow'));
        $this->get($path.'?page=3')->assertInertia(fn (Assert $page) => $page->where('seo.robots', 'index,follow,max-image-preview:large'));

        app(SettingService::class)->set('seo_deep_page_from', 3);
        $this->get($path.'?page=3')->assertInertia(fn (Assert $page) => $page->where('seo.robots', 'noindex,follow'));
    }

    public function test_search_and_member_pages_are_noindex_and_keep_their_own_title(): void
    {
        $this->get('/search?q=test')->assertInertia(fn (Assert $page) => $page
            ->where('seo.robots', 'noindex,follow')
            ->where('seo.title', null)
            ->where('seo.canonical', url('/search')));

        $this->actingAs(User::factory()->create())->get('/profile')->assertInertia(fn (Assert $page) => $page->where('seo.robots', 'noindex,follow'));
    }

    public function test_archive_canonical_keeps_the_selected_date(): void
    {
        $date = '1404-08-12';

        $this->get('/archive?date='.$date)->assertInertia(fn (Assert $page) => $page
            ->where('seo.canonical', url('/archive?date='.$date)));
    }

    public function test_static_page_and_tag_meta(): void
    {
        Page::create(['title' => ['fa' => 'درباره ما', 'en' => 'About'], 'body' => ['fa' => '<p>متن</p>', 'en' => '<p>text</p>'], 'slug' => ['fa' => 'darbare', 'en' => 'about'], 'seo_description' => ['fa' => 'توضیح درباره'], 'is_active' => true]);
        $news = $this->published();
        $tag = Tag::create(['name' => ['fa' => 'اقتصاد'], 'slug' => 'eghtesad', 'slug_en' => 'economy']);
        $news->tags()->attach($tag->id);
        Cache::flush();

        $this->get('/page/darbare')->assertInertia(fn (Assert $page) => $page
            ->where('seo.title', 'درباره ما | آوا نیوز')
            ->where('seo.description', 'توضیح درباره')
            ->where('seo.alternates.en', url('/en/page/about')));

        $this->get('/tag/eghtesad')->assertInertia(fn (Assert $page) => $page
            ->where('seo.alternates.en', url('/en/tag/economy'))
            ->where('seo.title', 'اقتصاد | آوا نیوز'));
    }

    public function test_mirrored_pages_get_hreflang_and_contact_keeps_its_title(): void
    {
        $this->get('/contact')->assertInertia(fn (Assert $page) => $page
            ->where('seo.alternates.fa', url('/contact'))
            ->where('seo.alternates.en', url('/en/contact'))
            ->where('seo.title', null));
    }

    public function test_default_share_image_comes_from_settings_when_page_has_none(): void
    {
        app(SettingService::class)->set('seo_default_image', 'branding/default-share.webp');
        Cache::flush();

        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('seo.image.url', url('/storage/branding/default-share.webp')));
    }

    public function test_feed_link_disappears_when_rss_feature_is_off(): void
    {
        Feature::query()->where('key', 'site_rss')->firstOrFail()->forceFill(['is_enabled' => false])->save();
        Cache::flush();

        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('seo.feeds', []));
    }

    public function test_admin_can_edit_templates_and_the_site_uses_them(): void
    {
        $this->actingAs($this->makePanelUser('chief_editor'), 'admin');
        $news = $this->published();
        $templates = PageMeta::DEFAULT_TEMPLATES;
        $templates['article']['title'] = '{title} — {category} — {site}';

        Livewire::test(ListSeoOptimizer::class)
            ->callAction('metaTemplates', ['templates' => $templates, 'deep_page_from' => 5, 'default_image' => ''])
            ->assertHasNoActionErrors();

        $this->assertSame(5, app(PageMeta::class)->deepPageFrom());
        $this->get($news->publicPath())->assertInertia(fn (Assert $page) => $page
            ->where('seo.title', $news->getTranslation('title', 'fa').' — '.$news->category->getTranslation('name', 'fa').' — آوا نیوز'));
    }

    public function test_reporter_cannot_open_the_seo_optimizer_at_all(): void
    {
        $this->actingAs($this->makePanelUser('reporter'), 'admin');

        Livewire::test(ListSeoOptimizer::class)->assertForbidden();
    }
}
