<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\Artisan;
use RuntimeException;

/**
 * ساخت یک پشتیبان کامل (دیتابیس + رسانه‌ها) با spatie/laravel-backup.
 * Artisan پشت این کلاس است تا تست‌ها جایگزینش کنند و mysqldump واقعی اجرا نشود.
 */
class BackupExecutor
{
    /** @throws RuntimeException اگر پشتیبان ساخته نشود */
    public function run(): void
    {
        $exitCode = Artisan::call('backup:run');

        if ($exitCode !== 0) {
            throw new RuntimeException('backup:run failed with exit code '.$exitCode);
        }
    }
}
