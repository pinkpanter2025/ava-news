<?php

namespace App\Jobs;

use App\Services\AdminActionException;
use App\Services\Backup\RestoreService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * بازگردانی دیتابیس در صف (کار طولانی است). فقط یک بار تلاش می‌شود؛
 * تکرار خودکار یک بازگردانی نیمه‌کاره می‌تواند وضع را بدتر کند، و خود سرویس برگشت به نسخه‌ی ایمنی را انجام می‌دهد.
 */
class RestoreDatabaseJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public readonly string $backupName, public readonly ?int $userId = null) {}

    public function handle(RestoreService $service): void
    {
        // بنر پنل باید تا پایان بازگردانی (حتی در خطا) وضعیت درستی نشان دهد.
        Cache::put('ava:backup:restore-running', true, now()->addHours(3));

        try {
            try {
                $service->restore($this->backupName, $this->userId);
            } catch (AdminActionException) {
                // پیام و لاگ را خود سرویس ثبت کرده است؛ job با خطا تمام نمی‌شود تا تکرار نشود
            }
        } finally {
            Cache::forget('ava:backup:restore-running');
        }
    }
}
