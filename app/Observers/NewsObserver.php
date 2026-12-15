<?php

namespace App\Observers;

use App\Enums\NewsStatus;
use App\Models\News;
use App\Services\Cache\SiteCache;
use App\Services\Media\MediaUsageSync;
use App\Services\News\NewsWorkflowException;
use App\Services\News\PendingNewsCounter;
use App\Services\News\RevisionRecorder;
use App\Services\Redirects\RedirectService;
use App\Services\Seo\NewsSeoScorer;
use App\Services\Slider\SliderService;
use App\Support\ReadingTime;

/**
 * قواعد خودکار خبر هنگام ذخیره.
 * چرا observer و نه صفحه Filament: خبر از چند مسیر ذخیره می‌شود (فرم، دکمه‌های وضعیت، عملیات گروهی، خط تولید هوش مصنوعی)
 * و همه باید زمان مطالعه، مهلت خبر فوری و تاریخچه را یکسان بگیرند.
 */
class NewsObserver
{
    /** مدت پیش‌فرض خبر فوری (ساعت) اگر تنظیم breaking_hours معتبر نباشد */
    private const DEFAULT_BREAKING_HOURS = 6;

    public function __construct(
        private readonly RevisionRecorder $revisions,
        private readonly SiteCache $siteCache,
        private readonly MediaUsageSync $mediaUsage,
        private readonly NewsSeoScorer $seoScorer,
        private readonly RedirectService $redirects,
    ) {}

    public function saving(News $news): void
    {
        // لایه‌ی دوم قفل «متن خام منبع» (لایه‌ی اول NewsWorkflow و لایه‌ی آخر قید CHECK دیتابیس): با هر ذخیره‌ی مدل
        if ($news->is_raw_source && in_array($news->status, NewsStatus::liveStatuses(), true)) {
            throw NewsWorkflowException::rawSource();
        }

        $this->assertLiveNewsHasFeaturedImage($news);
        $this->assertScheduledNewsHasFutureDate($news);

        if (! $news->exists || $news->isDirty('body')) {
            $news->reading_time = ReadingTime::minutes($this->bodyForReadingTime($news));
        }

        // فقط در لحظه تغییر وضعیت فوری: روشن شدن مهلت را از «حالا» شروع می‌کند، خاموش شدن آن را پاک می‌کند
        if ($news->isDirty('is_breaking')) {
            $news->breaking_until = $news->is_breaking ? now()->addHours($this->breakingHours()) : null;
        }
    }

    public function saved(News $news): void
    {
        $this->revisions->record($news);
        PendingNewsCounter::flush();
        $this->forgetSiteCache($news);
        $this->syncMediaUsage($news);
        $this->refreshSeoScore($news);
        $this->redirectChangedSlugs($news);
        $this->addToSliderWhenPublished($news);
        $this->markContentUpdated($news);
    }

    /**
     * زمان «ویرایش محتوایی» خبر منتشرشده (برای «به‌روزرسانی: …» در صفحه و dateModified اسکیما).
     * فقط وقتی خبر از قبل منتشرشده بوده و همین ذخیره تیتر، روتیتر، لید، متن یا تصویر شاخص را عوض کرده؛ تغییر وضعیت (انتشار)،
     * بازدید و بقیه‌ی فیلدها حساب نمی‌شوند. toBase(): بدون رویداد و بدون updated_at (حلقه نسازد).
     */
    private function markContentUpdated(News $news): void
    {
        if ($news->wasRecentlyCreated || $news->status !== NewsStatus::Published || $news->getOriginal('status') !== NewsStatus::Published) {
            return;
        }

        if (! $news->wasChanged(['title', 'kicker', 'lead', 'body', 'featured_media_id'])) {
            return;
        }

        $now = now();
        News::query()->whereKey($news->getKey())->toBase()->update(['content_updated_at' => $now]);
        $news->setAttribute('content_updated_at', $now);
        $news->syncOriginalAttribute('content_updated_at');
    }

    /**
     * خبری که تیک اسلایدر دارد، در لحظه‌ی ورود به حالت منتشرشده (یا رسیدن تصویر/تاریخ) وارد اسلایدر می‌شود.
     * چرا فقط با تغییر این ستون‌ها: ویرایش‌های معمولی نباید اسلایدی را که دبیر دستی خاموش کرده دوباره روشن کنند.
     */
    private function addToSliderWhenPublished(News $news): void
    {
        if ($news->show_in_slider && ($news->wasRecentlyCreated || $news->wasChanged(['status', 'published_at', 'featured_media_id', 'show_in_slider']))) {
            app(SliderService::class)->addWhenEligible($news);
        }
    }

    public function deleted(News $news): void
    {
        PendingNewsCounter::flush();
        $this->forgetEverythingAbout($news);
    }

    public function restored(News $news): void
    {
        PendingNewsCounter::flush();
        $this->forgetEverythingAbout($news);
    }

    public function forceDeleted(News $news): void
    {
        PendingNewsCounter::flush();
        $this->forgetEverythingAbout($news);
    }

    /**
     * نامک خبری که قبل و بعد از ذخیره «منتشرشده» است عوض شود، آدرس قدیمی باید با ۳۰۱ به آدرس تازه برود
     * (لینک‌های قدیمی، گوگل و شبکه‌های اجتماعی نشکنند). برای هر زبان جدا بررسی می‌شود.
     */
    private function redirectChangedSlugs(News $news): void
    {
        if (! $news->wasChanged('slug') || $news->getOriginal('status') !== NewsStatus::Published || $news->status !== NewsStatus::Published) {
            return;
        }

        $old = json_decode((string) $news->getRawOriginal('slug'), true);
        if (! is_array($old)) {
            return;
        }

        foreach (['fa', 'en'] as $locale) {
            // نسخه‌ی انگلیسی زیر /en است؛ بدون پیشوند، مسیر هر دو زبان یکی می‌شد.
            $this->redirects->handleSlugChange($news, (string) ($old[$locale] ?? ''), $news->getTranslation('slug', $locale, false), $locale === 'en' ? '/en' : '');
        }
    }

    /**
     * امتیاز سئو فقط وقتی دوباره حساب می‌شود که فیلد مؤثر در تحلیل عوض شده باشد (یا خبر تازه باشد).
     * برچسب‌ها بعد از ذخیره‌ی خبر همگام می‌شوند؛ امتیاز با شمارش برچسب در RevisionRecorder::syncTags دوباره حساب می‌شود.
     */
    private function refreshSeoScore(News $news): void
    {
        $fields = ['title', 'lead', 'body', 'slug', 'seo_title', 'seo_description', 'focus_keyword', 'featured_media_id'];

        if ($news->wasRecentlyCreated || $news->wasChanged($fields) || $news->seo_score === null) {
            $this->seoScorer->refresh($news);
        }
    }

    /**
     * جدول استفاده از رسانه فقط وقتی دوباره ساخته می‌شود که متن یا تصویر اصلی عوض شده باشد (یا خبر تازه باشد).
     * چرا اینجا: قفل حذف رسانه و «استفاده در خبرها» از این جدول می‌خوانند و فرم، دکمه‌ها و خط تولید همه از save() می‌گذرند.
     */
    private function syncMediaUsage(News $news): void
    {
        if ($news->wasRecentlyCreated || $news->wasChanged(['body', 'featured_media_id'])) {
            $this->mediaUsage->sync($news);
        }
    }

    /**
     * کش سایت فقط وقتی تازه می‌شود که فیلد مؤثر تغییر کرده باشد:
     * خبر فوری با فوری/مهلت/وضعیت و اسلاید با وضعیت/تصویر عوض می‌شود؛ خود فهرست خبرها با هر ذخیره.
     * (ساخت خبر تازه چیزی را به‌صورت جزئی عوض نمی‌کند، پس همه گروه‌ها تازه می‌شوند.)
     */
    private function forgetSiteCache(News $news): void
    {
        $this->siteCache->forgetNews((int) $news->getKey());

        if ($this->justCreated($news) || $news->wasChanged(['is_breaking', 'breaking_until', 'status', 'published_at'])) {
            $this->siteCache->forgetBreaking();
        }

        if ($this->justCreated($news) || $news->wasChanged(['status', 'published_at', 'featured_media_id'])) {
            $this->siteCache->forgetSlider();
        }
    }

    /**
     * آیا این ذخیره، ساخت خبر بود؟
     * چرا شرط دوم: wasRecentlyCreated تا آخر عمر همان نمونه true می‌ماند؛ ذخیره‌ی بعدیِ همان نمونه
     * (که تغییر ثبت‌شده دارد) ساخت حساب نمی‌شود.
     */
    private function justCreated(News $news): bool
    {
        return $news->wasRecentlyCreated && $news->getChanges() === [];
    }

    /** حذف/بازگردانی خبر، هم فهرست‌ها و هم اسلایدر و خبر فوری را تغییر می‌دهد */
    private function forgetEverythingAbout(News $news): void
    {
        $this->siteCache->forgetNews((int) $news->getKey());
        $this->siteCache->forgetBreaking();
        $this->siteCache->forgetSlider();
    }

    /**
     * خبر منتشرشده یا زمان‌بندی‌شده بدون تصویر اصلی ذخیره نمی‌شود.
     * چرا در observer: فرم، دکمه‌ها، دستور زمان‌بندی و API آینده همه از save() می‌گذرند؛
     * فقط هنگام تغییر وضعیت یا تصویر بررسی می‌شود تا ویرایش‌های بی‌ربط روی داده قدیمی قفل نشود.
     */
    private function assertLiveNewsHasFeaturedImage(News $news): void
    {
        if ($news->featured_media_id !== null || ! in_array($news->status, NewsStatus::liveStatuses(), true)) {
            return;
        }

        if ($news->exists && ! $news->isDirty(['status', 'featured_media_id'])) {
            return;
        }

        throw $news->getOriginal('featured_media_id') !== null
            ? NewsWorkflowException::cannotRemoveFeaturedImage()
            : NewsWorkflowException::missingFeaturedImage();
    }

    /** خبر زمان‌بندی‌شده باید تاریخ انتشار در آینده داشته باشد (هنگام زمان‌بندی یا تغییر تاریخ) */
    private function assertScheduledNewsHasFutureDate(News $news): void
    {
        if ($news->status !== NewsStatus::Scheduled) {
            return;
        }

        if ($news->exists && ! $news->isDirty(['status', 'published_at'])) {
            return;
        }

        if ($news->published_at === null || ! $news->published_at->isFuture()) {
            throw NewsWorkflowException::scheduleDateRequired();
        }
    }

    /** متن فارسی مبنای زمان مطالعه است؛ اگر نبود متن انگلیسی */
    private function bodyForReadingTime(News $news): string
    {
        $persian = $news->getTranslation('body', 'fa', false);

        return $persian !== '' ? $persian : $news->getTranslation('body', 'en', false);
    }

    private function breakingHours(): int
    {
        $hours = setting('breaking_hours', self::DEFAULT_BREAKING_HOURS);

        return is_numeric($hours) && (int) $hours > 0 ? (int) $hours : self::DEFAULT_BREAKING_HOURS;
    }
}
