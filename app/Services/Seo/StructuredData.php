<?php

namespace App\Services\Seo;

use App\Enums\NewsType;
use App\Models\News;
use App\Services\FeatureService;
use Illuminate\Support\Str;

/**
 * ساخت داده‌ی ساختاریافته‌ی schema.org (JSON-LD) برای گوگل.
 * همه‌ی متدها وقتی ویژگی «داده ساختاریافته» خاموش باشد آرایه‌ی خالی برمی‌گردانند.
 */
class StructuredData
{
    /** گوگل برای headline بیش از ۱۱۰ نویسه را نمی‌پذیرد */
    private const HEADLINE_LIMIT = 110;

    public function __construct(private readonly FeatureService $features, private readonly SiteIdentity $identity) {}

    /**
     * سازمان و وب‌سایت (با جستجوی سایت) برای صفحه‌ی اصلی.
     *
     * @return list<array<string, mixed>>
     */
    public function home(string $locale): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $base = $locale === 'en' ? url('/en') : url('/');
        $name = $this->identity->name($locale);

        return [
            $this->organization($locale),
            [
                '@type' => 'WebSite',
                '@id' => $base.'#website',
                'url' => $base,
                'name' => $name,
                'inLanguage' => $locale,
                'publisher' => ['@id' => $base.'#organization'],
                // نوار جستجوی گوگل از همین الگو استفاده می‌کند
                'potentialAction' => [
                    '@type' => 'SearchAction',
                    'target' => ['@type' => 'EntryPoint', 'urlTemplate' => url(($locale === 'en' ? '/en' : '').'/search').'?q={search_term_string}'],
                    'query-input' => 'required name=search_term_string',
                ],
            ],
        ];
    }

    /**
     * NewsArticle و (برای خبر ویدیویی با آدرس ویدیوی قابل‌تشخیص) VideoObject.
     *
     * @param  array<string, mixed>  $article  آرایه‌ی article صفحه (عنوان، لید، canonical، دسته، برچسب‌ها)
     * @return list<array<string, mixed>>
     */
    public function article(News $news, array $article, string $locale): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $canonical = (string) $article['canonical'];
        $title = (string) $article['title'];
        // روتیتر در schema.org عنوان جایگزین است (alternativeHeadline)
        $kicker = (string) ($article['kicker'] ?? '');
        $description = (string) ($article['lead'] ?? '');
        $images = $this->images($news);

        $node = [
            '@type' => 'NewsArticle',
            '@id' => $canonical.'#article',
            'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $canonical],
            'url' => $canonical,
            'headline' => Str::limit($title, self::HEADLINE_LIMIT, ''),
            'description' => $description,
            ...($kicker === '' ? [] : ['alternativeHeadline' => Str::limit($kicker, self::HEADLINE_LIMIT, '')]),
            'inLanguage' => $locale,
            'datePublished' => $news->published_at?->toIso8601String(),
            // آخرین ویرایش محتوایی؛ بدون آن، خود تاریخ انتشار (نه updated_at که با بازدید و وضعیت هم عوض می‌شود)
            'dateModified' => ($news->content_updated_at !== null && $news->published_at !== null && $news->content_updated_at->gt($news->published_at) ? $news->content_updated_at : $news->published_at)?->toIso8601String(),
            'author' => $this->author($article, $locale),
            'publisher' => $this->organization($locale, withContext: false),
        ];
        if ($images !== []) {
            $node['image'] = $images;
        }
        if (is_array($article['category'] ?? null)) {
            $node['articleSection'] = (string) $article['category']['name'];
        }
        $keywords = array_values(array_map(fn (array $tag): string => (string) $tag['name'], (array) ($article['tags'] ?? [])));
        if ($keywords !== []) {
            $node['keywords'] = implode(', ', $keywords);
        }

        $nodes = [$node];
        $video = $news->type === NewsType::Video ? $this->video($news, $title, $description, $images, $canonical, $locale) : null;
        if ($video !== null) {
            $nodes[] = $video;
        }

        return $nodes;
    }

    /**
     * مسیر صفحه؛ با کمتر از دو مرحله معنایی ندارد و ساخته نمی‌شود.
     *
     * @param  list<array{name: string, url: string|null}>  $crumbs  آخرین مورد (صفحه‌ی جاری) می‌تواند url خالی داشته باشد
     * @return list<array<string, mixed>>
     */
    public function breadcrumb(array $crumbs): array
    {
        if (! $this->enabled() || count($crumbs) < 2) {
            return [];
        }

        $items = [];
        foreach ($crumbs as $index => $crumb) {
            $item = ['@type' => 'ListItem', 'position' => $index + 1, 'name' => $crumb['name']];
            if ($crumb['url'] !== null && $crumb['url'] !== '') {
                $item['item'] = $this->identity->absolute($crumb['url']);
            }
            $items[] = $item;
        }

        return [['@type' => 'BreadcrumbList', 'itemListElement' => $items]];
    }

    /**
     * اولین ویدیوی قابل‌تشخیص در متن خبر: فایل ویدیو (contentUrl) یا صفحه‌ی پخش‌کننده (embedUrl).
     *
     * چرا لینک و نه تگ: پاک‌سازی متن خبر هر video/iframe را حذف می‌کند و تنها چیزی که از ویدیو در متن می‌ماند لینک است.
     * تگ‌های video/iframe هم برای متن‌های قدیمی یا آینده پشتیبانی می‌شوند.
     *
     * @return array{kind: 'contentUrl'|'embedUrl', url: string}|null
     */
    public function videoSource(string $html): ?array
    {
        if (preg_match('/<(?:video|source)\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']/i', $html, $match) === 1) {
            return ['kind' => 'contentUrl', 'url' => html_entity_decode($match[1])];
        }
        if (preg_match('/<iframe\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']/i', $html, $match) === 1) {
            return ['kind' => 'embedUrl', 'url' => html_entity_decode($match[1])];
        }

        preg_match_all('/<a\b[^>]*\bhref\s*=\s*["\']([^"\']+)["\']/i', $html, $links);
        foreach ($links[1] as $href) {
            $href = html_entity_decode($href);
            if (preg_match('#\.(?:mp4|webm|m3u8)(?:\?|$)#i', $href) === 1) {
                return ['kind' => 'contentUrl', 'url' => $href];
            }
            if (preg_match('#^https?://(?:www\.)?aparat\.com/v/([A-Za-z0-9]+)#', $href, $match) === 1) {
                return ['kind' => 'embedUrl', 'url' => 'https://www.aparat.com/video/video/embed/videohash/'.$match[1].'/vt/frame'];
            }
            if (preg_match('#^https?://(?:www\.)?(?:youtube\.com/watch\?(?:[^"\']*&)?v=|youtu\.be/)([A-Za-z0-9_-]{11})#', $href, $match) === 1) {
                return ['kind' => 'embedUrl', 'url' => 'https://www.youtube.com/embed/'.$match[1]];
            }
        }

        return null;
    }

    private function enabled(): bool
    {
        return $this->features->isEnabled('structured_data');
    }

    /** @return array<string, mixed> */
    private function organization(string $locale, bool $withContext = true): array
    {
        $base = $locale === 'en' ? url('/en') : url('/');
        $node = ['@type' => 'NewsMediaOrganization', 'name' => $this->identity->name($locale), 'url' => $base];
        if ($withContext) {
            $node['@id'] = $base.'#organization';
        }
        $logo = $this->identity->logoUrl();
        if ($logo !== null) {
            $node['logo'] = ['@type' => 'ImageObject', 'url' => $logo];
        }
        $sameAs = $this->identity->socialUrls();
        if ($withContext && $sameAs !== []) {
            $node['sameAs'] = $sameAs;
        }

        return $node;
    }

    /**
     * @param  array<string, mixed>  $article
     * @return array<string, mixed>
     */
    private function author(array $article, string $locale): array
    {
        $author = is_array($article['author'] ?? null) ? $article['author'] : null;
        if ($author === null) {
            // خبر بی‌نویسنده (مثلاً خودکار) به نام سازمان ثبت می‌شود؛ گوگل نویسنده‌ی خالی را نمی‌پسندد
            return ['@type' => 'Organization', 'name' => $this->identity->name($locale)];
        }

        $node = ['@type' => 'Person', 'name' => (string) $author['name']];
        if (! empty($author['url'])) {
            $node['url'] = $this->identity->absolute((string) $author['url']);
        }

        return $node;
    }

    /**
     * چند اندازه‌ی تصویر شاخص (آدرس کامل).
     *
     * @return list<string>
     */
    private function images(News $news): array
    {
        $media = $news->featuredMedia;
        if ($media === null) {
            return [];
        }

        return array_values(array_unique([
            $this->identity->absolute($media->urlForSize('large')),
            $this->identity->absolute($media->urlForSize('medium')),
        ]));
    }

    /**
     * @param  list<string>  $images
     * @return array<string, mixed>|null
     */
    private function video(News $news, string $title, string $description, array $images, string $canonical, string $locale): ?array
    {
        $body = (string) $news->getTranslation('body', $locale, false) ?: (string) $news->getTranslation('body', 'fa', false);
        $source = $this->videoSource($body);
        // بدون آدرس ویدیو، VideoObject نامعتبر است و گوگل خطا می‌دهد؛ پس ساخته نمی‌شود
        if ($source === null) {
            return null;
        }

        $node = [
            '@type' => 'VideoObject',
            'name' => Str::limit($title, self::HEADLINE_LIMIT, ''),
            'description' => $description !== '' ? $description : $title,
            'uploadDate' => $news->published_at?->toIso8601String(),
            $source['kind'] => $this->identity->absolute($source['url']),
            'inLanguage' => $locale,
            'mainEntityOfPage' => $canonical,
        ];
        if ($images !== []) {
            $node['thumbnailUrl'] = $images;
        }

        return $node;
    }
}
