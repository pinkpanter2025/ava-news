<?php

namespace Tests\Feature\Seo;

use App\Enums\NewsStatus;
use App\Models\Feature;
use App\Models\News;
use App\Models\Page;
use App\Models\Tag;
use App\Models\User;
use App\Support\AdminPanelPath;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use SimpleXMLElement;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** نقشه سایت، نقشه Google News، robots.txt و فید RSS خود سایت */
class SitemapAndFeedTest extends TestCase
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

    private function xml(string $path): SimpleXMLElement
    {
        $response = $this->get($path)->assertOk();
        $xml = simplexml_load_string((string) $response->getContent());
        $this->assertInstanceOf(SimpleXMLElement::class, $xml, "{$path} باید XML معتبر باشد");

        return $xml;
    }

    /** @return list<string> */
    private function locs(SimpleXMLElement $xml): array
    {
        $locs = [];
        foreach ($xml->children() as $node) {
            $locs[] = (string) $node->loc;
        }

        return $locs;
    }

    private function setFeature(string $key, bool $enabled): void
    {
        $feature = Feature::query()->where('key', $key)->firstOrFail();
        $feature->is_enabled = $enabled;
        $feature->save();
        Cache::flush();
    }

    public function test_index_lists_all_sections_and_news_pages(): void
    {
        $this->published();

        $locs = $this->locs($this->xml('/sitemap.xml'));

        $this->assertContains(url('/sitemap-news-1.xml'), $locs);
        $this->assertContains(url('/sitemap-categories.xml'), $locs);
        $this->assertContains(url('/sitemap-tags.xml'), $locs);
        $this->assertContains(url('/sitemap-pages.xml'), $locs);
        $this->assertContains(url('/sitemap-google-news.xml'), $locs);
    }

    public function test_news_sitemap_has_both_languages_with_hreflang_and_skips_drafts(): void
    {
        $withEnglish = $this->published(['en_enabled' => true]);
        $onlyFarsi = $this->published();
        $draft = $this->makeNews($this->author, NewsStatus::Draft);

        $content = (string) $this->get('/sitemap-news-1.xml')->assertOk()->getContent();
        $xml = simplexml_load_string($content);
        $locs = $this->locs($xml);

        $this->assertContains(url($withEnglish->publicPath('fa')), $locs);
        $this->assertContains(url('/en'.$withEnglish->publicPath('en')), $locs);
        $this->assertContains(url($onlyFarsi->publicPath('fa')), $locs);
        $this->assertNotContains(url('/en'.$onlyFarsi->publicPath('en')), $locs);
        $this->assertNotContains(url($draft->publicPath('fa')), $locs);
        $this->assertStringContainsString('hreflang="en" href="'.url('/en'.$withEnglish->publicPath('en')).'"', $content);
        $this->assertStringContainsString('hreflang="x-default"', $content);
        $this->get('/sitemap-news-2.xml')->assertNotFound();
    }

    public function test_news_sitemap_lists_every_published_news_on_the_first_page(): void
    {
        foreach (range(1, 3) as $ignored) {
            $this->published();
        }

        $this->assertCount(3, $this->locs($this->xml('/sitemap-news-1.xml')));
    }

    public function test_categories_tags_and_pages_sitemaps(): void
    {
        $news = $this->published();
        $tag = Tag::create(['name' => ['fa' => 'برچسب'], 'slug' => 'bar-chasb', 'slug_en' => 'tag-en']);
        $news->tags()->attach($tag->id);
        Tag::create(['name' => ['fa' => 'بی‌خبر'], 'slug' => 'bi-khabar']);
        Page::create(['title' => ['fa' => 'درباره'], 'body' => ['fa' => '<p>x</p>'], 'slug' => ['fa' => 'darbare', 'en' => 'about'], 'is_active' => true]);
        Page::create(['title' => ['fa' => 'پنهان'], 'body' => ['fa' => '<p>x</p>'], 'slug' => ['fa' => 'penhan'], 'is_active' => false]);
        Cache::flush();

        $categories = $this->locs($this->xml('/sitemap-categories.xml'));
        $this->assertContains(url('/category/'.rawurlencode((string) $news->category->getTranslation('slug', 'fa'))), $categories);

        $tags = $this->locs($this->xml('/sitemap-tags.xml'));
        $this->assertContains(url('/tag/bar-chasb'), $tags);
        $this->assertContains(url('/en/tag/tag-en'), $tags);
        $this->assertNotContains(url('/tag/bi-khabar'), $tags);

        $pages = $this->locs($this->xml('/sitemap-pages.xml'));
        $this->assertContains(url('/page/darbare'), $pages);
        $this->assertContains(url('/en/page/about'), $pages);
        $this->assertNotContains(url('/page/penhan'), $pages);
        $this->assertContains(url('/'), $pages);
        $this->assertContains(url('/en'), $pages);
    }

    public function test_pages_sitemap_omits_newsletter_when_feature_is_disabled(): void
    {
        $this->setFeature('newsletter', false);

        $this->assertNotContains(url('/newsletter'), $this->locs($this->xml('/sitemap-pages.xml')));
    }

    public function test_google_news_sitemap_only_has_the_last_48_hours(): void
    {
        $fresh = $this->published(['published_at' => now()->subHours(5), 'en_enabled' => true]);
        $old = $this->published(['published_at' => now()->subHours(49)]);

        $content = (string) $this->get('/sitemap-google-news.xml')->assertOk()->getContent();
        $locs = $this->locs(simplexml_load_string($content));

        $this->assertContains(url($fresh->publicPath('fa')), $locs);
        $this->assertContains(url('/en'.$fresh->publicPath('en')), $locs);
        $this->assertNotContains(url($old->publicPath('fa')), $locs);
        $this->assertStringContainsString('<news:language>fa</news:language>', $content);
        $this->assertStringContainsString('<news:language>en</news:language>', $content);
        $this->assertMatchesRegularExpression('#<news:publication_date>\d{4}-\d{2}-\d{2}T[^<]+</news:publication_date>#', $content);
    }

    public function test_sitemap_refreshes_automatically_when_news_is_published(): void
    {
        $this->published();
        $this->assertCount(1, $this->locs($this->xml('/sitemap-news-1.xml')));

        // بدون پاک کردن دستی کش: انتشار خبر جدید نسخه‌ی گروه خبر را عوض می‌کند
        $this->published();

        $this->assertCount(2, $this->locs($this->xml('/sitemap-news-1.xml')));
    }

    public function test_robots_txt_is_dynamic_and_never_leaks_the_admin_path(): void
    {
        $response = $this->get('/robots.txt')->assertOk();
        $body = (string) $response->getContent();

        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('Disallow: /search', $body);
        $this->assertStringContainsString('Disallow: /profile', $body);
        $this->assertStringContainsString('Sitemap: '.url('/sitemap.xml'), $body);
        $adminPath = trim((string) AdminPanelPath::resolve(), '/');
        $this->assertStringNotContainsString($adminPath, $body);

        $this->setFeature('sitemap', false);
        $this->assertStringNotContainsString('Sitemap:', (string) $this->get('/robots.txt')->getContent());
        $this->get('/sitemap.xml')->assertNotFound();
        $this->get('/sitemap-google-news.xml')->assertNotFound();
    }

    public function test_admin_panel_responses_are_noindex(): void
    {
        $adminPath = '/'.trim((string) AdminPanelPath::resolve(), '/');

        $this->get($adminPath.'/login')->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }

    public function test_site_feed_is_valid_rss_in_both_languages(): void
    {
        $news = $this->published(['en_enabled' => true]);
        $this->published();

        $rss = $this->xml('/rss.xml');
        $this->assertSame('2.0', (string) $rss['version']);
        $this->assertCount(2, $rss->channel->item);
        $item = $rss->channel->item[0];
        $this->assertNotSame('', (string) $item->title);
        $this->assertStringStartsWith('http', (string) $item->link);
        $this->assertNotSame('', (string) $item->pubDate);
        $this->assertSame('fa', (string) $rss->channel->language);

        $en = $this->xml('/en/rss.xml');
        $this->assertSame('en', (string) $en->channel->language);
        $this->assertCount(1, $en->channel->item);
        $this->assertSame(url('/en'.$news->publicPath('en')), (string) $en->channel->item[0]->link);
    }

    public function test_category_feed_only_has_that_category_and_unknown_is_404(): void
    {
        $first = $this->published();
        $other = $this->makeCategory('ورزشی');
        $this->published(['category_id' => $other->id]);
        Cache::flush();

        $slug = rawurlencode((string) $first->category->getTranslation('slug', 'fa'));
        $rss = $this->xml('/rss/category/'.$slug.'.xml');

        $this->assertCount(1, $rss->channel->item);
        $this->assertSame(url($first->publicPath('fa')), (string) $rss->channel->item[0]->link);
        $this->get('/rss/category/no-such-category.xml')->assertNotFound();

        $this->setFeature('site_rss', false);
        $this->get('/rss.xml')->assertNotFound();
    }
}
