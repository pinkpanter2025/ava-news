<?php

namespace App\Jobs;

use App\Models\TextReplacementRun;
use App\Services\TextReplace\TextReplaceService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * اجرای «جایگزینی متن» در صف.
 * چرا صف: جایگزینی در هزاران خبر با ذخیره‌ی مدل (تاریخچه، ایندکس، ریدایرکت) طول می‌کشد و نباید درخواست پنل را نگه دارد؛
 * پیشرفت در خود رکورد اجرا ثبت می‌شود و صفحه‌ی ابزار آن را نشان می‌دهد. تکرار خودکار ندارد تا یک جایگزینی دو بار انجام نشود.
 */
class RunTextReplacement implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly int $runId) {}

    public function handle(TextReplaceService $service): void
    {
        $run = TextReplacementRun::query()->with('user')->find($this->runId);

        if ($run !== null) {
            $service->execute($run);
        }
    }

    /** کار وسط راه از بین رفت (مثلاً timeout)؛ اجرا «ناموفق» علامت می‌خورد تا صفحه برای همیشه «در حال اجرا» نماند */
    public function failed(?Throwable $exception): void
    {
        TextReplacementRun::query()->whereKey($this->runId)
            ->whereIn('status', [TextReplacementRun::STATUS_PENDING, TextReplacementRun::STATUS_RUNNING])
            ->update(['status' => TextReplacementRun::STATUS_FAILED, 'error' => 'اجرا نیمه‌کاره ماند؛ تغییرهای انجام‌شده قابل برگرداندن‌اند.', 'finished_at' => now()]);
    }
}
