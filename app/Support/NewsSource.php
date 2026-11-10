<?php

namespace App\Support;

use App\Models\ImportMapEntry;
use App\Models\News;
use App\Models\RssFeed;
use App\Models\RssItem;
use Illuminate\Database\Eloquent\Builder;

/**
 * منبع ساخته‌شدن خبر: دستی، RSS (با نام فید)، واردشده از بکاپ یا ایمپورت اکسل.
 * چرا بدون ستون «منبع»: سه نشانه‌ی موجود (rss_item_id، نگاشت ورود، news_import_id) همیشه درست‌اند و دو منبع هم‌زمان ندارند.
 */
class NewsSource
{
    public const MANUAL = 'manual';

    public const RSS = 'rss';

    public const BACKUP = 'backup';

    public const EXCEL = 'excel';

    /** @return array<string, string> */
    public static function options(): array
    {
        return [self::MANUAL => 'دستی', self::RSS => 'RSS', self::BACKUP => 'واردشده از بکاپ', self::EXCEL => 'ایمپورت اکسل'];
    }

    /**
     * ستون‌های کمکی فهرست (زیرکوئری‌های ایندکس‌دار؛ بدون N+1): دسته‌ی بکاپ و نام فید RSS.
     *
     * @return array<string, Builder<*>>
     */
    public static function selects(): array
    {
        return [
            'imported_batch' => ImportMapEntry::query()->select('batch_id')->whereColumn('target_id', 'news.id')->where('entity', 'news')->limit(1),
            'rss_feed_title' => RssFeed::query()->select('rss_feeds.title')
                ->join('rss_items', 'rss_items.rss_feed_id', '=', 'rss_feeds.id')
                ->whereColumn('rss_items.id', 'news.rss_item_id')->limit(1),
        ];
    }

    /** نوع منبع یک خبر (نیازمند ستون‌های کمکی selects() در کوئری) */
    public static function of(News $news): string
    {
        return match (true) {
            $news->getAttribute('rss_item_id') !== null || $news->is_auto_generated => self::RSS,
            $news->getAttribute('imported_batch') !== null => self::BACKUP,
            $news->getAttribute('news_import_id') !== null => self::EXCEL,
            default => self::MANUAL,
        };
    }

    /** برچسب کوتاه برای ستون و فرم؛ برای RSS نام فید هم می‌آید */
    public static function label(News $news): string
    {
        $type = self::of($news);

        if ($type !== self::RSS) {
            return self::options()[$type];
        }

        $feed = $news->getAttribute('rss_feed_title');

        return is_string($feed) && $feed !== '' ? 'RSS · '.$feed : 'RSS';
    }

    /** برچسب منبع برای یک خبر تکی (فرم ویرایش)؛ ستون‌های کمکی را خودش می‌خواند */
    public static function labelFor(News $news): string
    {
        $row = News::withTrashed()->select(['id', 'is_auto_generated', 'rss_item_id', 'news_import_id'])->addSelect(self::selects())->whereKey($news->getKey())->first();

        return $row === null ? self::options()[self::MANUAL] : self::label($row);
    }

    /**
     * فیلتر فهرست بر اساس نوع منبع (و فید برای RSS).
     *
     * @param  Builder<News>  $query
     * @return Builder<News>
     */
    public static function filter(Builder $query, ?string $type, ?int $feedId = null): Builder
    {
        $backup = fn () => ImportMapEntry::query()->select('target_id')->where('entity', 'news');

        return match ($type) {
            self::RSS => $feedId !== null
                ? $query->whereIn('news.rss_item_id', RssItem::query()->select('id')->where('rss_feed_id', $feedId))
                : $query->where(fn (Builder $inner) => $inner->whereNotNull('news.rss_item_id')->orWhere('news.is_auto_generated', true)),
            self::BACKUP => $query->whereIn('news.id', $backup()),
            self::EXCEL => $query->whereNotNull('news.news_import_id'),
            self::MANUAL => $query->whereNull('news.rss_item_id')->where('news.is_auto_generated', false)->whereNull('news.news_import_id')->whereNotIn('news.id', $backup()),
            default => $query,
        };
    }
}
