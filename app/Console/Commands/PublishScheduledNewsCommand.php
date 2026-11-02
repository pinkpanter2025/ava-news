<?php

namespace App\Console\Commands;

use App\Enums\NewsStatus;
use App\Models\News;
use App\Services\News\NewsWorkflow;
use App\Services\News\NewsWorkflowException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * انتشار خودکار خبرهای زمان‌بندی‌شده‌ای که وقتشان رسیده (هر دقیقه از scheduler).
 *
 * چرا هر خبر جدا: هر خبر با save() تکی از NewsWorkflow می‌گذرد تا نسخه تاریخچه، لاگ فعالیت و
 * پاک‌شدن کش صف تأیید اجرا شود (update گروهی هیچ‌کدام را اجرا نمی‌کند) و خطای یک خبر بقیه را متوقف نکند.
 * هم‌زمانی: در scheduler با withoutOverlapping و داخل NewsWorkflow با قفل ردیف، تا یک خبر دوبار منتشر نشود.
 */
class PublishScheduledNewsCommand extends Command
{
    /** سقف پیش‌فرض تعداد خبر در هر اجرا؛ باقی‌مانده در اجرای دقیقه بعد منتشر می‌شود */
    private const DEFAULT_LIMIT = 200;

    protected $signature = 'ava:publish-scheduled
        {--limit=200 : Maximum number of due news items to process in one run}';

    protected $description = 'Publish scheduled news whose publish time has arrived';

    public function handle(NewsWorkflow $workflow): int
    {
        $limit = max(1, (int) ($this->option('limit') ?: self::DEFAULT_LIMIT));

        // فقط شناسه‌ها خوانده می‌شوند؛ خبر کامل داخل تراکنش و با قفل دوباره خوانده می‌شود
        $ids = News::query()
            ->where('status', NewsStatus::Scheduled->value)
            ->where('published_at', '<=', now())
            ->orderBy('published_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $published = 0;
        $rejected = 0;
        $failed = 0;

        foreach ($ids as $id) {
            try {
                $workflow->publishDue((int) $id);
                $published++;
                $this->line("Published news #{$id}.");
            } catch (NewsWorkflowException $exception) {
                // خبر بدون تصویر منتشر نمی‌شود؛ خبری که همین حالا توسط نمونه دیگر منتشر شده هم رد حساب می‌شود
                $rejected++;
                $this->warn("Skipped news #{$id}: ".$this->reasonFor($exception));
                Log::warning('Scheduled news was not published.', ['news_id' => $id, 'reason' => $this->reasonFor($exception)]);
            } catch (Throwable $exception) {
                // خطای غیرمنتظره (مثلاً دیتابیس) گزارش می‌شود ولی خبرهای بعدی ادامه پیدا می‌کنند
                $failed++;
                report($exception);
                $this->error("Failed to publish news #{$id}.");
            }
        }

        $this->info("Published: {$published}. Rejected: {$rejected}.".($failed > 0 ? " Failed: {$failed}." : ''));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** دلیل انگلیسی برای ترمینال و لاگ (پیام خود استثنا فارسی و برای پنل است) */
    private function reasonFor(NewsWorkflowException $exception): string
    {
        return $exception->getCode() === NewsWorkflowException::CODE_MISSING_IMAGE
            ? 'no featured image'
            : 'no longer due (already published or changed)';
    }
}
