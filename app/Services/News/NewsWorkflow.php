<?php

namespace App\Services\News;

use App\Enums\NewsStatus;
use App\Models\News;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * تنها مسیر تغییر وضعیت خبر (ارسال، انتشار، زمان‌بندی، رد).
 *
 * چرا یک سرویس مرکزی: فرم، دکمه‌های تکی و عملیات گروهی همگی از اینجا می‌گذرند،
 * پس قانون «انتشار بدون تصویر اصلی ممکن نیست» و بررسی دسترسی را نمی‌شود دور زد.
 * هر خبر جداگانه با save() ذخیره می‌شود (نه update گروهی) تا observer نسخه تاریخچه،
 * لاگ فعالیت و پاک‌شدن کش شمارنده هر بار اجرا شود.
 * اجرای خودکار انتشار خبرهای زمان‌بندی‌شده (scheduled → published) با job زمان‌بندی جداگانه انجام می‌شود،
 * ولی آن job هم باید publish() همین سرویس را صدا بزند.
 */
class NewsWorkflow
{
    /** سقف طول دلیل رد (نویسه) */
    public const REJECT_REASON_MAX_LENGTH = 1000;

    /** ارسال برای بررسی: پیش‌نویس یا ردشده → منتظر تأیید */
    public function submit(News $news, User $actor): News
    {
        $this->authorize($actor, 'submit', $news);

        if (! in_array($news->status, [NewsStatus::Draft, NewsStatus::Rejected], true)) {
            throw NewsWorkflowException::cannotSubmit();
        }

        $news->status = NewsStatus::Pending;
        // دلیل رد قدیمی بعد از ارسال مجدد دیگر معنا ندارد؛ نسخه‌های قبلی در تاریخچه (revisions) می‌مانند
        $news->reject_reason = null;

        return $this->persist($news);
    }

    /** انتشار فوری */
    public function publish(News $news, User $actor): News
    {
        $this->authorize($actor, 'publish', $news);
        $this->assertCanGoLive($news);

        if ($news->status === NewsStatus::Published) {
            throw NewsWorkflowException::alreadyPublished();
        }

        $news->status = NewsStatus::Published;
        // تاریخ خالی یا آینده (از زمان‌بندی قبلی) یعنی «همین الان»؛ تاریخ گذشته که دبیر دستی گذاشته حفظ می‌شود
        if ($news->published_at === null || $news->published_at->isFuture()) {
            $news->published_at = now();
        }
        $news->reject_reason = null;

        return $this->persist($news);
    }

    /** زمان‌بندی انتشار برای آینده */
    public function schedule(News $news, User $actor, CarbonInterface $publishAt): News
    {
        $this->authorize($actor, 'publish', $news);
        $this->assertCanGoLive($news);

        if ($news->status === NewsStatus::Published) {
            throw NewsWorkflowException::alreadyPublished();
        }
        if (! $publishAt->isFuture()) {
            throw NewsWorkflowException::scheduleMustBeInFuture();
        }

        $news->status = NewsStatus::Scheduled;
        $news->published_at = $publishAt;
        $news->reject_reason = null;

        return $this->persist($news);
    }

    /** رد خبر با دلیل اجباری */
    public function reject(News $news, User $actor, string $reason): News
    {
        $this->authorize($actor, 'reject', $news);

        $reason = trim($reason);
        if ($reason === '') {
            throw NewsWorkflowException::rejectReasonRequired();
        }
        if ($news->status === NewsStatus::Rejected) {
            throw NewsWorkflowException::alreadyRejected();
        }

        $news->status = NewsStatus::Rejected;
        $news->reject_reason = mb_substr($reason, 0, self::REJECT_REASON_MAX_LENGTH);

        return $this->persist($news);
    }

    /**
     * انتشار گروهی؛ خبر ناموفق (مثلاً بدون تصویر) بقیه را متوقف نمی‌کند.
     *
     * @param  iterable<News>  $newsItems
     */
    public function publishMany(iterable $newsItems, User $actor): BulkResult
    {
        return $this->each($newsItems, fn (News $news) => $this->publish($news, $actor));
    }

    /**
     * رد گروهی با یک دلیل مشترک.
     *
     * @param  iterable<News>  $newsItems
     */
    public function rejectMany(iterable $newsItems, User $actor, string $reason): BulkResult
    {
        return $this->each($newsItems, fn (News $news) => $this->reject($news, $actor, $reason));
    }

    /**
     * اجرای یک عملیات روی هر خبر جدا؛ فقط خطای گردش کار گزارش می‌شود و خطای برنامه‌نویسی پنهان نمی‌شود.
     *
     * @param  iterable<News>  $newsItems
     * @param  callable(News): mixed  $operation
     */
    private function each(iterable $newsItems, callable $operation): BulkResult
    {
        $result = new BulkResult;

        foreach ($newsItems as $news) {
            try {
                $operation($news);
                $result->addSuccess($news);
            } catch (NewsWorkflowException $exception) {
                $result->addFailure($news, $exception->getMessage());
            }
        }

        return $result;
    }

    /** قانون مشترک انتشار و زمان‌بندی: تصویر اصلی الزامی است */
    private function assertCanGoLive(News $news): void
    {
        if ($news->featured_media_id === null) {
            throw NewsWorkflowException::missingFeaturedImage();
        }
    }

    private function authorize(User $actor, string $ability, News $news): void
    {
        if (! Gate::forUser($actor)->allows($ability, $news)) {
            throw NewsWorkflowException::forbidden();
        }
    }

    /** ذخیره با save() تا observer و لاگ اجرا شوند */
    private function persist(News $news): News
    {
        DB::transaction(fn (): bool => $news->save());

        return $news;
    }
}
