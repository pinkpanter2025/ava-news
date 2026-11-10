<?php

namespace App\Services\Site;

use App\Models\Category;
use App\Models\Media;
use App\Models\News;
use App\Models\PageVisit;
use App\Support\PersianFormat;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * تبدیل خبر به «کارت» سبک برای سایت عمومی (فهرست‌ها، اسلایدر، ستون‌ها).
 *
 * چرا یک جا: همه‌ی صفحه‌ها (خانه، دسته، برچسب، جستجو) یک شکل کارت و یک قالب کوئری دارند؛
 * متن کامل خبر (body) هرگز در فهرست‌ها بارگذاری نمی‌شود و رابطه‌ها از پیش (eager) خوانده می‌شوند تا N+1 نباشد.
 */
class NewsCardPresenter
{
    /** ستون‌های لازم کارت؛ body عمداً نیست */
    private const COLUMNS = ['id', 'title', 'kicker', 'lead', 'slug', 'type', 'is_breaking', 'breaking_until', 'category_id', 'featured_media_id', 'published_at', 'views_count', 'reading_time', 'en_enabled'];

    /**
     * کوئری پایه‌ی کارت‌ها: منتشرشده، در دسته‌ی قابل‌نمایش، با رابطه‌های پیش‌بارگذاری‌شده.
     *
     * @param  list<int>  $visibleCategoryIds
     * @return Builder<News>
     */
    public function baseQuery(array $visibleCategoryIds, string $locale): Builder
    {
        return $this->decorate(News::query(), $visibleCategoryIds, $locale);
    }

    /**
     * همان قالب کوئری روی یک کوئری دلخواه (مثلاً کوئری Scout در جستجو).
     *
     * @param  Builder<News>  $query
     * @param  list<int>  $visibleCategoryIds
     * @return Builder<News>
     */
    public function decorate(Builder $query, array $visibleCategoryIds, string $locale): Builder
    {
        return $query
            ->select(self::COLUMNS)
            ->published()
            ->whereIn('category_id', $visibleCategoryIds)
            ->when($locale === 'en', fn (Builder $inner) => $inner->where('en_enabled', true))
            ->with([
                'category' => fn (BelongsTo $relation) => $relation->select(['id', 'name', 'slug', 'parent_id']),
                'featuredMedia' => fn (BelongsTo $relation) => $relation->select(['id', 'path', 'disk', 'sizes', 'alt', 'width', 'height']),
            ]);
    }

    /**
     * پربازدیدترین خبرهای منتشرشده از یک تاریخ به بعد.
     *
     * @param  list<int>  $visibleCategoryIds
     * @param  list<int>  $excludeIds
     * @return Collection<int, News>
     */
    public function topViewed(array $visibleCategoryIds, string $locale, DateTimeInterface $since, int $limit, array $excludeIds = []): Collection
    {
        return $this->baseQuery($visibleCategoryIds, $locale)
            ->where('published_at', '>=', $since)
            ->when($excludeIds !== [], fn (Builder $query) => $query->whereNotIn('id', $excludeIds))
            ->orderByDesc('views_count')->orderByDesc('published_at')
            ->limit($limit)
            ->get();
    }

    /**
     * پربازدیدترین خبرها بر اساس بازدیدهای ثبت‌شده در بازه (از page_visits)، نه شمارنده‌ی کل views_count.
     *
     * چرا: شمارنده‌ی کل با بازه‌ی انتشار فیلتر می‌شد و بازه‌ی کوتاه‌تر همیشه زیرمجموعه‌ی بازه‌ی بلندتر بود،
     * پس دو فهرست یکسان درمی‌آمدند. اینجا خود بازدیدهای همان بازه شمرده می‌شوند.
     *
     * @param  list<int>  $visibleCategoryIds
     * @param  list<int>  $excludeIds
     * @return EloquentCollection<int, News>
     */
    public function topByVisits(array $visibleCategoryIds, string $locale, DateTimeInterface $since, int $limit, array $excludeIds = []): EloquentCollection
    {
        $visits = fn () => PageVisit::query()
            ->where('visitable_type', News::class)
            ->where('visited_at', '>=', $since);

        return $this->baseQuery($visibleCategoryIds, $locale)
            ->addSelect(['recent_visits' => $visits()->selectRaw('count(*)')->whereColumn('visitable_id', 'news.id')])
            ->whereIn('id', $visits()->select('visitable_id')->distinct())
            ->when($excludeIds !== [], fn (Builder $query) => $query->whereNotIn('id', $excludeIds))
            ->orderByDesc('recent_visits')->orderByDesc('published_at')
            ->limit($limit)
            ->get();
    }

    /**
     * کارت چند خبر پشت هم.
     *
     * @param  iterable<News>  $news
     * @return list<array<string, mixed>>
     */
    public function cards(iterable $news, string $locale): array
    {
        $cards = [];
        foreach ($news as $item) {
            $cards[] = $this->card($item, $locale);
        }

        return $cards;
    }

    /**
     * @return array{id: int, title: string, kicker: string, lead: string, url: string, type: string, breaking: bool, image: array{src: string, thumb: string, large: string, alt: string, width: int, height: int}|null, category: array{name: string, url: string}|null, date: string, views: string, reading_time: int}
     */
    public function card(News $news, string $locale): array
    {
        $prefix = $locale === 'en' ? '/en' : '';
        $category = $news->category;
        $media = $news->featuredMedia;

        return [
            'id' => $news->id,
            'title' => $this->text($news, 'title', $locale),
            'kicker' => $this->text($news, 'kicker', $locale),
            'lead' => $this->text($news, 'lead', $locale),
            'url' => $prefix.$news->publicPath($locale),
            'type' => $news->type->value,
            'breaking' => $news->is_breaking && $news->breaking_until !== null && $news->breaking_until->isFuture(),
            'image' => $media instanceof Media ? $this->image($media, $news, $locale) : null,
            'category' => $category instanceof Category ? [
                'name' => $this->text($category, 'name', $locale),
                'url' => $prefix.'/category/'.rawurlencode($this->text($category, 'slug', $locale)),
            ] : null,
            'date' => $this->dateLabel($news, $locale),
            'views' => $locale === 'fa' ? PersianFormat::number($news->views_count) : number_format($news->views_count),
            'reading_time' => $news->reading_time,
        ];
    }

    /**
     * @return array{src: string, srcset: string, thumb: string, large: string, alt: string, width: int, height: int}
     */
    private function image(Media $media, News $news, string $locale): array
    {
        $sizes = $media->sizes ?? [];
        $medium = $sizes['medium'] ?? ['width' => $media->width ?? 800, 'height' => $media->height ?? 450];

        return [
            'src' => $media->urlForSize('medium'),
            // مرورگر از میان نسخه‌های WebP مناسب‌ترین را برای عرض و تراکم صفحه برمی‌دارد
            'srcset' => $media->srcset(),
            'thumb' => $media->urlForSize('thumb'),
            'large' => $media->urlForSize('large'),
            // اگر متن جایگزین ثبت نشده باشد، تیتر خبر جای آن می‌نشیند (دسترس‌پذیری)
            'alt' => $this->alt($media) ?: $this->text($news, 'title', $locale),
            'width' => (int) $medium['width'],
            'height' => (int) $medium['height'],
        ];
    }

    /** متن جایگزین تصویر (ستون JSON دوزبانه یا رشته‌ی ساده) */
    private function alt(Media $media): string
    {
        $raw = $media->getRawOriginal('alt');
        if (! is_string($raw) || $raw === '') {
            return '';
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? (string) ($decoded[app()->getLocale()] ?? $decoded['fa'] ?? '') : $raw;
    }

    private function dateLabel(News $news, string $locale): string
    {
        if ($news->published_at === null) {
            return '';
        }

        return $locale === 'fa' ? PersianFormat::ago($news->published_at) : $news->published_at->diffForHumans();
    }

    /** مقدار ترجمه‌شده؛ اگر نسخه‌ی زبان خالی بود به فارسی برمی‌گردد */
    private function text(News|Category $model, string $field, string $locale): string
    {
        // فیلد اختیاری (مثل لید) ممکن است null باشد
        $value = (string) $model->getTranslation($field, $locale, false);

        return $value !== '' ? $value : (string) $model->getTranslation($field, 'fa', false);
    }
}
