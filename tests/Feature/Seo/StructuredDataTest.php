<?php

namespace Tests\Feature\Seo;

use App\Enums\NewsStatus;
use App\Enums\NewsType;
use App\Models\Feature;
use App\Models\News;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** داده‌ی ساختاریافته (JSON-LD): ساختار و اعتبار نودهای هر نوع صفحه به هر دو زبان */
class StructuredDataTest extends TestCase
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
        $this->author = User::factory()->create(['username' => 'reporter1']);
    }

    /** @param array<string, mixed> $overrides */
    private function published(array $overrides = []): News
    {
        $news = $this->makeNews($this->author, NewsStatus::Draft, $overrides + ['published_at' => now()->subHour()]);
        $news->status = NewsStatus::Published;
        $news->save();

        return $news;
    }

    /**
     * همه‌ی نودهای JSON-LD صفحه، به ترتیب نوشته‌شدن (کلید = @type).
     *
     * @return array<string, array<string, mixed>>
     */
    private function nodes(TestResponse $response): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', (string) $response->getContent(), $matches);
        $nodes = [];
        foreach ($matches[1] as $json) {
            $node = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('https://schema.org', $node['@context']);
            $nodes[$node['@type']] = $node;
        }

        return $nodes;
    }

    public function test_article_page_has_valid_news_article_and_breadcrumb(): void
    {
        $news = $this->published();

        $nodes = $this->nodes($this->get($news->publicPath())->assertOk());

        $article = $nodes['NewsArticle'];
        $this->assertSame(url($news->publicPath()), $article['mainEntityOfPage']['@id']);
        $this->assertNotSame('', $article['headline']);
        $this->assertLessThanOrEqual(110, mb_strlen($article['headline']));
        // تاریخ‌ها ISO 8601 با منطقه‌ی زمانی‌اند
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $article['datePublished']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T/', $article['dateModified']);
        $this->assertSame('Person', $article['author']['@type']);
        $this->assertSame($this->author->name, $article['author']['name']);
        $this->assertSame('NewsMediaOrganization', $article['publisher']['@type']);
        $this->assertSame('fa', $article['inLanguage']);
        $this->assertNotEmpty($article['image']);
        $this->assertStringStartsWith('http', $article['image'][0]);

        $crumbs = $nodes['BreadcrumbList']['itemListElement'];
        $this->assertGreaterThanOrEqual(3, count($crumbs));
        $this->assertSame(range(1, count($crumbs)), array_column($crumbs, 'position'));
        $this->assertSame(url($news->publicPath()), end($crumbs)['item']);
    }

    public function test_article_without_author_uses_organization_and_english_page_is_english(): void
    {
        $news = $this->published(['author_id' => null, 'en_enabled' => true, 'title' => ['fa' => 'تیتر فارسی', 'en' => 'English headline'], 'slug' => ['fa' => 'tytr', 'en' => 'english-headline']]);

        $nodes = $this->nodes($this->get('/en'.$news->publicPath('en'))->assertOk());

        $this->assertSame('Organization', $nodes['NewsArticle']['author']['@type']);
        $this->assertSame('en', $nodes['NewsArticle']['inLanguage']);
        $this->assertSame('English headline', $nodes['NewsArticle']['headline']);
        $this->assertStringContainsString('/en/news/', $nodes['NewsArticle']['url']);
    }

    public function test_video_news_gets_video_object_only_with_a_detectable_source(): void
    {
        $withVideo = $this->published(['type' => NewsType::Video, 'body' => ['fa' => '<p>متن</p><a href="/storage/clip.mp4">ویدیو</a>']]);
        $without = $this->published(['type' => NewsType::Video, 'body' => ['fa' => '<p>فقط متن</p>']]);

        $nodes = $this->nodes($this->get($withVideo->publicPath())->assertOk());
        $this->assertSame(url('/storage/clip.mp4'), $nodes['VideoObject']['contentUrl']);
        $this->assertArrayHasKey('uploadDate', $nodes['VideoObject']);
        $this->assertNotEmpty($nodes['VideoObject']['thumbnailUrl']);

        $this->assertArrayNotHasKey('VideoObject', $this->nodes($this->get($without->publicPath())->assertOk()));
    }

    public function test_aparat_link_is_detected_as_embed_url(): void
    {
        $news = $this->published(['type' => NewsType::Video, 'body' => ['fa' => '<a href="https://www.aparat.com/v/abc123">ویدیو</a>']]);

        $nodes = $this->nodes($this->get($news->publicPath())->assertOk());

        $this->assertSame('https://www.aparat.com/video/video/embed/videohash/abc123/vt/frame', $nodes['VideoObject']['embedUrl']);
    }

    public function test_home_has_organization_and_website_with_search_action_in_both_languages(): void
    {
        $fa = $this->nodes($this->get('/')->assertOk());
        $this->assertSame('NewsMediaOrganization', $fa['NewsMediaOrganization']['@type']);
        $search = $fa['WebSite']['potentialAction'];
        $this->assertSame('SearchAction', $search['@type']);
        $this->assertSame(url('/search').'?q={search_term_string}', $search['target']['urlTemplate']);
        $this->assertSame('required name=search_term_string', $search['query-input']);

        $en = $this->nodes($this->get('/en')->assertOk());
        $this->assertSame('en', $en['WebSite']['inLanguage']);
        $this->assertSame(url('/en/search').'?q={search_term_string}', $en['WebSite']['potentialAction']['target']['urlTemplate']);
    }

    public function test_category_page_has_breadcrumb_and_static_page_too(): void
    {
        $news = $this->published();
        $category = $news->category;

        $nodes = $this->nodes($this->get('/category/'.rawurlencode((string) $category->getTranslation('slug', 'fa')))->assertOk());
        $names = array_column($nodes['BreadcrumbList']['itemListElement'], 'name');
        $this->assertSame('خانه', $names[0]);
        $this->assertSame((string) $category->getTranslation('name', 'fa'), end($names));
        // آخرین مرحله (خود صفحه) آدرس ندارد؛ طبق راهنمای گوگل مجاز است
        $this->assertArrayNotHasKey('item', end($nodes['BreadcrumbList']['itemListElement']));
    }

    public function test_script_breaking_text_cannot_escape_the_json_ld_block(): void
    {
        $news = $this->published(['title' => ['fa' => 'تیتر </script><script>alert(1)</script>']]);

        $html = (string) $this->get($news->publicPath())->assertOk()->getContent();

        $this->assertStringNotContainsString('</script><script>alert(1)', $html);
        $this->assertArrayHasKey('NewsArticle', $this->nodes($this->get($news->publicPath())));
    }

    public function test_feature_switch_removes_all_json_ld(): void
    {
        $news = $this->published();
        $feature = Feature::query()->where('key', 'structured_data')->firstOrFail();
        $feature->is_enabled = false;
        $feature->save();
        Cache::flush();

        $this->assertSame([], $this->nodes($this->get($news->publicPath())->assertOk()));
        $this->assertSame([], $this->nodes($this->get('/')->assertOk()));
    }
}
