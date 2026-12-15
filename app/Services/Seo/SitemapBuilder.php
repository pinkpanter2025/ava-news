<?php

namespace App\Services\Seo;

use App\Models\Category;
use App\Models\News;
use App\Models\Page;
use App\Models\Tag;
use App\Services\Cache\SiteCache;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * ساخت نقشه‌های سایت (sitemap index، بخش‌ها و نقشه Google News).
 *
 * چرا کش با نسخه‌ی گروه (SiteCache): هر انتشار یا ویرایش خبر، دسته، برچسب یا صفحه نسخه‌ی گروهش را عوض می‌کند و
 * نقشه‌ی بعدی تازه ساخته می‌شود؛ TTL کوتاه هم برای خبرهایی است که ساعت انتشارشان فرا می‌رسد بی‌آنکه مدل تغییر کند.
 * هر URL فارسی و (اگر نسخه‌ی انگلیسی دارد) انگلیسی جداگانه می‌آید و هر دو hreflang کامل دارند.
 */
class SitemapBuilder
{
    /** تعداد خبر در هر فایل نقشه (هر خبر حداکثر دو URL؛ سقف گوگل ۵۰ هزار است) */
    public const NEWS_PER_PAGE = 1000;

    /** نقشه‌ی Google News فقط خبرهای این بازه (ساعت) را می‌خواهد */
    public const GOOGLE_NEWS_HOURS = 48;

    /** سقف خبر در نقشه‌ی Google News (قانون گوگل: حداکثر ۱۰۰۰) */
    private const GOOGLE_NEWS_LIMIT = 1000;

    private const TTL = 600;

    /** صفحه‌های ثابت سایت که مسیر مشخص دارند (مسیر بدون پیشوند زبان) */
    private const STATIC_PATHS = ['/', '/multimedia', '/contact', '/newsletter'];

    public function __construct(private readonly SiteCache $cache, private readonly SiteIdentity $identity) {}

    /** فهرست نقشه‌ها (sitemap index) */
    public function index(): string
    {
        return $this->cached('index', function (): string {
            $pages = max(1, (int) ceil($this->newsQuery()->count() / self::NEWS_PER_PAGE));
            $now = now()->toAtomString();

            $locations = [];
            for ($page = 1; $page <= $pages; $page++) {
                $locations[] = url("/sitemap-news-{$page}.xml");
            }
            array_push($locations, url('/sitemap-categories.xml'), url('/sitemap-tags.xml'), url('/sitemap-pages.xml'), url('/sitemap-google-news.xml'));

            $body = '';
            foreach ($locations as $location) {
                $body .= '<sitemap><loc>'.$this->e($location).'</loc><lastmod>'.$now.'</lastmod></sitemap>';
            }

            return '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.$body.'</sitemapindex>'."\n";
        });
    }

    /** یک صفحه از نقشه‌ی خبرها؛ null اگر صفحه وجود ندارد */
    public function news(int $page): ?string
    {
        $total = (int) ceil($this->newsQuery()->count() / self::NEWS_PER_PAGE);
        if ($page < 1 || $page > max(1, $total)) {
            return null;
        }

        return $this->cached("news:{$page}", function () use ($page): string {
            $rows = $this->newsQuery()
                ->select(['id', 'slug_fa', 'slug_en', 'en_enabled', 'published_at', 'content_updated_at'])
                ->orderByDesc('id')
                ->forPage($page, self::NEWS_PER_PAGE)
                ->get();

            $entries = [];
            foreach ($rows as $news) {
                $fa = url('/news/'.$news->id.'/'.rawurlencode((string) $news->getAttribute('slug_fa')));
                $en = $this->hasEnglish($news) ? url('/en/news/'.$news->id.'/'.rawurlencode((string) $news->getAttribute('slug_en'))) : null;
                $entries[] = [$fa, $en, $news->content_updated_at ?? $news->published_at];
            }

            return $this->urlset($entries);
        });
    }

    /** نقشه‌ی دسته‌ها */
    public function categories(): string
    {
        return $this->cached('categories', function (): string {
            $entries = [];
            foreach (Category::query()->publiclyVisible()->orderBy('id')->get(['id', 'slug_fa', 'slug_en', 'updated_at']) as $category) {
                $fa = url('/category/'.rawurlencode((string) $category->getAttribute('slug_fa')));
                $en = (string) $category->getAttribute('slug_en') !== '' ? url('/en/category/'.rawurlencode((string) $category->getAttribute('slug_en'))) : null;
                $entries[] = [$fa, $en, $category->updated_at];
            }

            return $this->urlset($entries);
        });
    }

    /** نقشه‌ی برچسب‌ها؛ برچسب بدون خبر منتشرشده صفحه‌ی خالی است و نمی‌آید */
    public function tags(): string
    {
        return $this->cached('tags', function (): string {
            $tags = Tag::query()
                ->whereHas('news', fn (Builder $query) => $query->published()->whereIn('category_id', $this->visibleCategoryIds()))
                ->orderBy('id')
                ->get(['id', 'slug', 'slug_en', 'updated_at']);

            $entries = [];
            foreach ($tags as $tag) {
                $entries[] = [
                    url('/tag/'.rawurlencode($tag->slug)),
                    $tag->slug_en !== null && $tag->slug_en !== '' ? url('/en/tag/'.rawurlencode($tag->slug_en)) : null,
                    $tag->updated_at,
                ];
            }

            return $this->urlset($entries);
        });
    }

    /** نقشه‌ی صفحه‌های ثابت: صفحه‌های داخل مدیریت صفحات، صفحه اصلی و بخش‌های ثابت سایت */
    public function pages(): string
    {
        return $this->cached('pages', function (): string {
            $entries = [];
            // خبرنامه در حالت خاموش ۴۰۴ است؛ نقشه‌ی سایت نباید آدرس ناموجود را تبلیغ کند.
            $staticPaths = feature('newsletter')
                ? self::STATIC_PATHS
                : array_filter(self::STATIC_PATHS, fn (string $path): bool => $path !== '/newsletter');

            foreach ($staticPaths as $path) {
                $entries[] = [url($path), $path === '/' ? url('/en') : url('/en'.$path), null];
            }
            foreach (Page::query()->where('is_active', true)->orderBy('id')->get(['id', 'slug_fa', 'slug_en', 'updated_at']) as $page) {
                $fa = url('/page/'.rawurlencode((string) $page->getAttribute('slug_fa')));
                $en = (string) $page->getAttribute('slug_en') !== '' ? url('/en/page/'.rawurlencode((string) $page->getAttribute('slug_en'))) : null;
                $entries[] = [$fa, $en, $page->updated_at];
            }

            return $this->urlset($entries);
        });
    }

    /** نقشه‌ی Google News: فقط خبرهای ۴۸ ساعت اخیر، فارسی و انگلیسی */
    public function googleNews(): string
    {
        return $this->cached('google-news', function (): string {
            $rows = $this->newsQuery()
                ->where('published_at', '>=', now()->subHours(self::GOOGLE_NEWS_HOURS))
                ->select(['id', 'title', 'slug_fa', 'slug_en', 'en_enabled', 'published_at'])
                ->orderByDesc('published_at')
                ->limit(self::GOOGLE_NEWS_LIMIT)
                ->get();

            $body = '';
            foreach ($rows as $news) {
                $body .= $this->newsEntry(url('/news/'.$news->id.'/'.rawurlencode((string) $news->getAttribute('slug_fa'))), 'fa', (string) $news->getTranslation('title', 'fa', false), $news->published_at);
                if ($this->hasEnglish($news) && (string) $news->getTranslation('title', 'en', false) !== '') {
                    $body .= $this->newsEntry(url('/en/news/'.$news->id.'/'.rawurlencode((string) $news->getAttribute('slug_en'))), 'en', (string) $news->getTranslation('title', 'en', false), $news->published_at);
                }
            }

            return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
                .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:news="http://www.google.com/schemas/sitemap-news/0.9">'
                .$body.'</urlset>'."\n";
        });
    }

    /** @return Builder<News> */
    private function newsQuery(): Builder
    {
        return News::query()->published()->whereIn('category_id', $this->visibleCategoryIds());
    }

    /** @return list<int> */
    private function visibleCategoryIds(): array
    {
        /** @var list<int> */
        return $this->cache->remember(SiteCache::GROUP_CATEGORIES, 'visible-ids', self::TTL, fn (): array => array_values(Category::query()->publiclyVisible()->pluck('id')->all()));
    }

    /** نسخه‌ی انگلیسی فقط وقتی هست که خبر برای انگلیسی روشن و نامک انگلیسی داشته باشد (همان قاعده‌ی صفحه‌ی خبر) */
    private function hasEnglish(News $news): bool
    {
        return $news->en_enabled && (string) $news->getAttribute('slug_en') !== '';
    }

    private function newsEntry(string $loc, string $language, string $title, ?CarbonInterface $published): string
    {
        return '<url><loc>'.$this->e($loc).'</loc><news:news><news:publication><news:name>'.$this->e($this->identity->name($language)).'</news:name>'
            .'<news:language>'.$language.'</news:language></news:publication>'
            .'<news:publication_date>'.($published?->toAtomString() ?? now()->toAtomString()).'</news:publication_date>'
            .'<news:title>'.$this->e($title).'</news:title></news:news></url>';
    }

    /**
     * urlset با hreflang: هر ورودی [آدرس فارسی، آدرس انگلیسی یا null، آخرین تغییر].
     *
     * @param  list<array{0: string, 1: string|null, 2: CarbonInterface|null}>  $entries
     */
    private function urlset(array $entries): string
    {
        $body = '';
        foreach ($entries as [$fa, $en, $modified]) {
            $alternates = $en === null ? '' : $this->alternate('fa', $fa).$this->alternate('en', $en).$this->alternate('x-default', $fa);
            $lastmod = $modified === null ? '' : '<lastmod>'.$modified->toAtomString().'</lastmod>';

            $body .= '<url><loc>'.$this->e($fa).'</loc>'.$lastmod.$alternates.'</url>';
            if ($en !== null) {
                $body .= '<url><loc>'.$this->e($en).'</loc>'.$lastmod.$alternates.'</url>';
            }
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">'
            .$body.'</urlset>'."\n";
    }

    private function alternate(string $language, string $href): string
    {
        return '<xhtml:link rel="alternate" hreflang="'.$language.'" href="'.$this->e($href).'"/>';
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** @param  \Closure(): string  $build */
    private function cached(string $name, \Closure $build): string
    {
        // نقشه به دسته‌ها، برچسب‌ها و صفحه‌ها هم وابسته است؛ نسخه‌ی همه در کلید می‌آید
        $versions = $this->cache->version(SiteCache::GROUP_CATEGORIES).$this->cache->version(SiteCache::GROUP_TAGS).$this->cache->version(SiteCache::GROUP_PAGES);

        return $this->cache->remember(SiteCache::GROUP_NEWS, "sitemap:{$name}:{$versions}", self::TTL, $build);
    }
}
