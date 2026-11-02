<?php

namespace App\Observers;

use App\Models\News;
use App\Services\News\PendingNewsCounter;
use App\Services\News\RevisionRecorder;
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

    public function __construct(private readonly RevisionRecorder $revisions) {}

    public function saving(News $news): void
    {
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
    }

    public function deleted(News $news): void
    {
        PendingNewsCounter::flush();
    }

    public function restored(News $news): void
    {
        PendingNewsCounter::flush();
    }

    public function forceDeleted(News $news): void
    {
        PendingNewsCounter::flush();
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
