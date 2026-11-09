<?php

namespace App\Services\Seo;

use App\Models\Category;
use App\Models\News;
use App\Services\Cache\SiteCache;
use App\Services\Site\NewsCardPresenter;

/**
 * فید RSS 2.0 خود سایت (کل سایت و هر دسته، فارسی و انگلیسی).
 * فقط لید خبر در فید می‌آید نه متن کامل، تا خواننده برای خواندن به سایت بیاید.
 */
class FeedBuilder
{
    private const LIMIT = 30;

    private const TTL = 300;

    public function __construct(
        private readonly SiteCache $cache,
        private readonly NewsCardPresenter $presenter,
        private readonly SiteIdentity $identity,
    ) {}

    /** فید کل سایت */
    public function site(string $locale): string
    {
        return $this->cached("site:{$locale}", fn (): string => $this->render($locale, $this->identity->name($locale), $locale === 'en' ? url('/en') : url('/'), url(($locale === 'en' ? '/en' : '').'/rss.xml'), null));
    }

    /** فید یک دسته (با زیردسته‌های قابل‌نمایش)؛ null اگر دسته نیست یا پنهان است */
    public function category(string $slug, string $locale): ?string
    {
        $category = Category::query()->publiclyVisible()->where($locale === 'en' ? 'slug_en' : 'slug_fa', $slug)->first(['id', 'name', 'slug']);
        if ($category === null) {
            return null;
        }

        $name = (string) $category->getTranslation('name', $locale, false) ?: (string) $category->getTranslation('name', 'fa', false);
        $prefix = $locale === 'en' ? '/en' : '';
        $slugForLocale = (string) $category->getTranslation('slug', $locale, false) ?: $slug;

        return $this->cached("category:{$category->id}:{$locale}", fn (): string => $this->render(
            $locale,
            $this->identity->name($locale).' - '.$name,
            url($prefix.'/category/'.rawurlencode($slugForLocale)),
            url($prefix.'/rss/category/'.rawurlencode($slugForLocale).'.xml'),
            $category,
        ));
    }

    private function render(string $locale, string $title, string $link, string $self, ?Category $category): string
    {
        $visibleIds = array_values(Category::query()->publiclyVisible()->pluck('id')->all());
        $ids = $category === null ? $visibleIds : array_values(array_intersect(
            $visibleIds,
            [$category->id, ...Category::query()->where('parent_id', $category->id)->pluck('id')->all()],
        ));

        $items = $this->presenter->baseQuery($visibleIds, $locale)
            ->whereIn('category_id', $ids)
            ->orderByDesc('published_at')
            ->limit(self::LIMIT)
            ->get();

        $body = '';
        foreach ($items as $news) {
            $body .= $this->item($news, $locale);
        }

        $tagline = $this->identity->tagline($locale);
        $built = $items->first()->published_at ?? now();

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:media="http://search.yahoo.com/mrss/"><channel>'
            .'<title>'.$this->e($title).'</title><link>'.$this->e($link).'</link>'
            .'<description>'.$this->e($tagline !== '' ? $tagline : $title).'</description>'
            .'<language>'.$locale.'</language><lastBuildDate>'.$built->toRssString().'</lastBuildDate>'
            .'<atom:link href="'.$this->e($self).'" rel="self" type="application/rss+xml"/>'
            .$body.'</channel></rss>'."\n";
    }

    private function item(News $news, string $locale): string
    {
        $url = url(($locale === 'en' ? '/en' : '').$news->publicPath($locale));
        $title = (string) $news->getTranslation('title', $locale, false) ?: (string) $news->getTranslation('title', 'fa', false);
        $lead = (string) $news->getTranslation('lead', $locale, false) ?: (string) $news->getTranslation('lead', 'fa', false);

        $xml = '<item><title>'.$this->e($title).'</title><link>'.$this->e($url).'</link>'
            .'<guid isPermaLink="true">'.$this->e($url).'</guid>'
            .'<pubDate>'.($news->published_at?->toRssString() ?? '').'</pubDate>'
            .'<description>'.$this->e($lead).'</description>';

        $category = $news->category;
        if ($category !== null) {
            $xml .= '<category>'.$this->e((string) ($category->getTranslation('name', $locale, false) ?: $category->getTranslation('name', 'fa', false))).'</category>';
        }
        if ($news->featuredMedia !== null) {
            $image = $this->identity->absolute($news->featuredMedia->urlForSize('medium'));
            $xml .= '<media:content url="'.$this->e($image).'" medium="image"/>';
        }

        return $xml.'</item>';
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** @param  \Closure(): string  $build */
    private function cached(string $name, \Closure $build): string
    {
        return $this->cache->remember(SiteCache::GROUP_NEWS, "feed:{$name}:".$this->cache->version(SiteCache::GROUP_CATEGORIES), self::TTL, $build);
    }
}
