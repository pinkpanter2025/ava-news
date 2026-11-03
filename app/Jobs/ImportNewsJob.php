<?php

namespace App\Jobs;

use App\Models\NewsImport;
use App\Services\News\Import\NewsImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * پردازش یک ایمپورت اکسل اخبار در صف.
 *
 * tries=1: تلاش دوباره روی ردیف‌های نیمه‌پردازش‌شده خبر تکراری نمی‌سازد (ردیف تکراری رد می‌شود) ولی گزارش را
 * گمراه می‌کرد؛ پس در صورت خطای غیرمنتظره، ایمپورت «ناموفق» ثبت می‌شود و دبیر خودش دوباره آپلود می‌کند.
 */
class ImportNewsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** ۵۰۰ ردیف با تراکنش جدا برای هر ردیف؛ ۱۰ دقیقه حاشیه‌ی امن است */
    public int $timeout = 600;

    public function __construct(public readonly int $importId) {}

    public function handle(NewsImportService $service): void
    {
        $import = NewsImport::query()->find($this->importId);

        if ($import === null) {
            return;
        }

        $service->process($import);
    }

    public function failed(Throwable $exception): void
    {
        $import = NewsImport::query()->find($this->importId);

        if ($import !== null) {
            app(NewsImportService::class)->fail($import, 'پردازش فایل با خطای غیرمنتظره متوقف شد.');
        }
    }
}
