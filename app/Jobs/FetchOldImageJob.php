<?php

namespace App\Jobs;

use App\Models\ImportMapEntry;
use App\Services\Import\OldSite\OldImageFetcher;
use App\Services\Import\OldSite\OldSiteThrottle;
use App\Services\Import\OldSite\RetryableFetchException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * دانلود عکس یک خبر واردشده از سایت قبلی خودمان (یک job برای هر خبر).
 * قابل ادامه: خبرِ تمام‌شده دوباره دانلود نمی‌شود. خطای گذرا (۴۲۹، ۵xx) با فاصله‌ی افزایشی تکرار می‌شود و اگر خطاها پشت‌سرهم زیاد شد،
 * همه‌ی jobها تا چند دقیقه صبر می‌کنند (قطع‌کننده‌ی مدار OldSiteThrottle) بدون اینکه تلاش آن‌ها شمرده شود.
 */
class FetchOldImageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    public int $timeout = 120;

    public function __construct(public readonly int $entryId) {}

    /** @return list<int> فاصله‌ی تلاش‌های دوباره (ثانیه) */
    public function backoff(): array
    {
        return [30, 60, 120, 300, 600];
    }

    public function handle(OldImageFetcher $fetcher, OldSiteThrottle $throttle): void
    {
        $entry = ImportMapEntry::query()->find($this->entryId);
        if ($entry === null || OldImageFetcher::isFinished($entry)) {
            return;
        }

        $halted = $throttle->haltedSeconds();
        if ($halted > 0) {
            // توقف خودکار؛ این انتظار «تلاش» حساب نمی‌شود
            $this->release($halted);

            return;
        }

        try {
            $fetcher->fetch($entry);
            $throttle->success();
        } catch (RetryableFetchException $exception) {
            $throttle->failure();

            throw $exception;
        }
    }

    /** همه‌ی تلاش‌ها تمام شد: ناموفق ثبت می‌شود (با --retry-failed دوباره امتحان می‌شود) */
    public function failed(?Throwable $exception): void
    {
        $entry = ImportMapEntry::query()->find($this->entryId);
        if ($entry === null || OldImageFetcher::isFinished($entry)) {
            return;
        }

        $meta = (array) $entry->meta;
        $meta['status'] = OldImageFetcher::FAILED;
        $meta['reason'] = 'retries_exhausted';
        $meta['finished_at'] = now()->toIso8601String();
        $entry->meta = $meta;
        $entry->save();
    }
}
