<?php

namespace App\Models;

use App\Observers\SliderItemObserver;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * آیتم اسلایدر صفحه اصلی
 *
 * @property int $id
 * @property int $news_id
 * @property int $sort_order
 * @property CarbonInterface|null $active_until
 */
#[Fillable(['news_id', 'sort_order', 'active_until'])]
#[ObservedBy(SliderItemObserver::class)]
class SliderItem extends Model
{
    /** مقدار پیش‌فرض تعداد اسلاید سایت اگر تنظیم slider_count معتبر نباشد */
    public const DEFAULT_SITE_COUNT = 5;

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'active_until' => 'datetime',
        ];
    }

    /**
     * اسلایدهای فعال: بدون تاریخ پایان یا با تاریخ پایان در آینده.
     * چرا scope و نه حذف: اسلاید منقضی پاک نمی‌شود؛ فقط دیگر «فعال» حساب نمی‌شود و دبیر می‌تواند دوباره فعالش کند.
     *
     * @param  Builder<SliderItem>  $query
     * @return Builder<SliderItem>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where(fn (Builder $inner) => $inner
            ->whereNull($query->qualifyColumn('active_until'))
            ->orWhere($query->qualifyColumn('active_until'), '>', now()));
    }

    /**
     * اسلایدهایی که واقعاً در سایت نمایش داده می‌شوند: فعال + خبرِ منتشرشده، حذف‌نشده و دارای تصویر اصلی.
     * (whereHas روی News خودش حذف نرم را اعمال می‌کند.)
     *
     * @param  Builder<SliderItem>  $query
     * @return Builder<SliderItem>
     */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->active()->whereHas('news', fn (Builder $news) => $news
            ->published()
            ->whereNotNull('featured_media_id'));
    }

    /**
     * اسلایدهای سایت: نمایش‌دادنی، به ترتیب، و فقط به تعداد تنظیم slider_count.
     * چرا سقف اینجا: دبیر می‌تواند بیشتر از سقف اسلاید فعال کند (فقط هشدار می‌گیرد)، ولی سایت از سقف بیشتر نشان نمی‌دهد.
     *
     * @param  Builder<SliderItem>  $query
     * @return Builder<SliderItem>
     */
    public function scopeForSite(Builder $query): Builder
    {
        return $query->publiclyVisible()->orderBy('sort_order')->orderBy('id')->limit(self::siteCount());
    }

    /** تعداد اسلاید مجاز در سایت از تنظیمات */
    public static function siteCount(): int
    {
        $count = setting('slider_count', self::DEFAULT_SITE_COUNT);

        return is_numeric($count) && (int) $count > 0 ? (int) $count : self::DEFAULT_SITE_COUNT;
    }

    /** آیا تاریخ پایان گذشته است؟ */
    public function isExpired(): bool
    {
        return $this->active_until !== null && ! $this->active_until->isFuture();
    }

    /**
     * خبر اسلاید، حتی اگر حذف نرم شده باشد (فقط برای نمایش در پنل؛ scopeهای سایت از news() استفاده می‌کنند
     * که خبر حذف‌شده را کنار می‌گذارد).
     *
     * @return BelongsTo<News, $this>
     */
    public function newsWithTrashed(): BelongsTo
    {
        return $this->belongsTo(News::class, 'news_id')->withTrashed();
    }

    /**
     * رابطه news
     *
     * @return BelongsTo<News, $this>
     */
    public function news(): BelongsTo
    {
        return $this->belongsTo(News::class);
    }
}
