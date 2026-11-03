<?php

namespace App\Services\Slider;

use App\Models\News;
use App\Models\SliderItem;
use App\Services\AdminActionException;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * مدیریت اسلایدر صفحه اصلی.
 *
 * قواعد: فقط خبر منتشرشده‌ی دارای تصویر اصلی وارد اسلایدر می‌شود و یک خبر دو اسلاید فعال ندارد.
 * چرا «خاموش کردن» با active_until = اکنون و بدون حذف: ستون جدید یا پاک‌کردن داده لازم نیست،
 * سابقه اسلاید می‌ماند و دبیر دوباره می‌تواند همان را روشن کند (ترتیب قبلی هم حفظ می‌شود).
 * همه تغییرات با save() مدل است تا observer کش اسلایدر اجرا شود.
 */
class SliderService
{
    /**
     * خبرهای قابل افزودن: منتشرشده، دارای تصویر اصلی و بدون اسلاید فعال.
     * (اسلاید منقضی مانع نیست؛ افزودن دوباره همان را دوباره فعال می‌کند.)
     *
     * @return Builder<News>
     */
    public function eligibleNews(): Builder
    {
        return News::query()
            ->published()
            ->whereNotNull('featured_media_id')
            ->whereNotIn('id', SliderItem::query()->active()->select('news_id'));
    }

    /**
     * افزودن خبر به اسلایدر.
     *
     * @throws AdminActionException
     */
    public function add(int $newsId, ?CarbonInterface $activeUntil = null): SliderItem
    {
        return DB::transaction(function () use ($newsId, $activeUntil): SliderItem {
            $news = News::query()->lockForUpdate()->find($newsId, ['id', 'status', 'published_at', 'featured_media_id']);

            $this->assertCanBeInSlider($news);
            $this->assertEndDateIsFuture($activeUntil);

            return $this->activate($newsId, $activeUntil);
        });
    }

    /**
     * تغییر تاریخ پایان نمایش یک اسلاید (خالی = بدون پایان). تاریخ باید در آینده باشد؛
     * با تاریخ آینده، اسلاید منقضی دوباره فعال می‌شود.
     *
     * @throws AdminActionException
     */
    public function updateEndDate(SliderItem $item, ?CarbonInterface $activeUntil): SliderItem
    {
        $this->assertEndDateIsFuture($activeUntil);

        // اسلایدی که دوباره فعال می‌شود نباید با اسلاید فعال دیگر همان خبر یکی شود
        $wasActive = ! $item->isExpired();
        if (! $wasActive && SliderItem::query()->active()->where('news_id', $item->news_id)->whereKeyNot($item->getKey())->exists()) {
            throw new AdminActionException('این خبر هم‌اکنون اسلاید فعال دیگری دارد.');
        }

        $item->active_until = $activeUntil;
        $item->save();

        return $item;
    }

    /**
     * کلید «نمایش در اسلایدر» فرم خبر.
     * روشن: اسلاید فعال می‌شود/ساخته می‌شود. خاموش: اسلاید فعال، منقضی می‌شود (حذف نمی‌شود).
     *
     * @throws AdminActionException
     */
    public function setVisibility(News $news, bool $visible): void
    {
        DB::transaction(function () use ($news, $visible): void {
            if ($visible) {
                if ($this->isInSlider($news)) {
                    return;
                }

                $fresh = News::query()->whereKey($news->getKey())->lockForUpdate()->first(['id', 'status', 'published_at', 'featured_media_id']);
                $this->assertCanBeInSlider($fresh);
                $this->activate((int) $news->getKey(), null);

                return;
            }

            $this->deactivate((int) $news->getKey());
        });
    }

    /**
     * ورود خودکار خبری که تیک «نمایش در اسلایدر» دارد، به‌محض اینکه واقعاً منتشر شده و تصویر دارد
     * (انتشار دستی، گروهی یا زمان‌بندی‌شده؛ NewsObserver آن را صدا می‌زند). اگر هنوز شرایط را ندارد، بی‌صدا رد می‌شود.
     */
    public function addWhenEligible(News $news): void
    {
        if (! $news->show_in_slider || $news->featured_media_id === null || $this->isInSlider($news)) {
            return;
        }

        try {
            $this->setVisibility($news, true);
        } catch (AdminActionException) {
            // خبر هنوز منتشر نشده است؛ تیک می‌ماند و انتشار بعدی دوباره امتحان می‌کند
        }
    }

    /** آیا خبر همین حالا یک اسلاید فعال دارد؟ */
    public function isInSlider(News $news): bool
    {
        return SliderItem::query()->active()->where('news_id', $news->getKey())->exists();
    }

    /** تعداد اسلایدهای فعال (برای هشدار سقف) */
    public function activeCount(): int
    {
        return SliderItem::query()->active()->count();
    }

    /**
     * هشدار اگر اسلایدهای فعال از تعداد نمایش سایت بیشتر باشند (خطا نیست؛ سایت فقط به تعداد مجاز نشان می‌دهد).
     */
    public function overLimitWarning(): ?string
    {
        $active = $this->activeCount();
        $limit = SliderItem::siteCount();

        if ($active <= $limit) {
            return null;
        }

        return "تعداد اسلایدهای فعال ({$active}) از تعداد نمایش سایت ({$limit}) بیشتر است؛ سایت فقط {$limit} اسلاید اول را نشان می‌دهد.";
    }

    /**
     * خبر باید منتشرشده (و تاریخش رسیده) و دارای تصویر اصلی باشد.
     *
     * @throws AdminActionException
     */
    private function assertCanBeInSlider(?News $news): void
    {
        if ($news === null) {
            throw new AdminActionException('خبر انتخاب‌شده پیدا نشد.');
        }

        $isLive = News::query()->published()->whereKey($news->getKey())->exists();
        if (! $isLive) {
            throw new AdminActionException('فقط خبر منتشرشده می‌تواند در اسلایدر باشد.');
        }

        if ($news->featured_media_id === null) {
            throw new AdminActionException('خبر بدون تصویر اصلی نمی‌تواند در اسلایدر باشد.');
        }
    }

    /**
     * @throws AdminActionException
     */
    private function assertEndDateIsFuture(?CarbonInterface $activeUntil): void
    {
        if ($activeUntil !== null && ! $activeUntil->isFuture()) {
            throw new AdminActionException('تاریخ پایان نمایش باید در آینده باشد.');
        }
    }

    /**
     * اسلاید فعال: اگر قبلاً اسلاید (منقضی) داشته همان دوباره فعال می‌شود، وگرنه یکی تازه در انتهای فهرست ساخته می‌شود.
     *
     * @throws AdminActionException
     */
    private function activate(int $newsId, ?CarbonInterface $activeUntil): SliderItem
    {
        if (SliderItem::query()->active()->where('news_id', $newsId)->exists()) {
            throw new AdminActionException('این خبر هم‌اکنون در اسلایدر است.');
        }

        $item = SliderItem::query()->where('news_id', $newsId)->orderByDesc('id')->first() ?? new SliderItem(['news_id' => $newsId]);

        $item->active_until = $activeUntil;
        // اسلاید تازه (یا دوباره‌فعال‌شده) آخر فهرست می‌نشیند
        $item->sort_order = (int) SliderItem::query()->max('sort_order') + 1;
        $item->save();

        return $item;
    }

    /** همه اسلایدهای فعال خبر منقضی می‌شوند (با save تکی تا کش پاک شود) */
    private function deactivate(int $newsId): void
    {
        SliderItem::query()->active()->where('news_id', $newsId)->get()->each(function (SliderItem $item): void {
            $item->active_until = now();
            $item->save();
        });
    }
}
