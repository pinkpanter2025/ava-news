<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Backup\BackupExecutor;
use App\Services\Backup\SiteBackupBuilder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * «پشتیبان‌گیری همین حالا» در صف: dump دیتابیس و فشرده‌سازی رسانه‌ها طول می‌کشد و نباید درخواست صفحه را نگه دارد.
 */
class RunBackupJob implements ShouldQueue
{
    use Queueable;

    /** تلاش دوباره پشتیبان تکراری نمی‌سازد؛ یک بار کافی است */
    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public readonly ?int $userId = null, public readonly string $type = SiteBackupBuilder::TYPE_FULL) {}

    public function handle(BackupExecutor $executor): void
    {
        $causer = $this->userId === null ? null : User::query()->find($this->userId);

        try {
            $executor->run($this->type);
        } catch (Throwable $exception) {
            report($exception);
            activity('backups')->causedBy($causer)->event('backup_failed')->withProperties(['type' => $this->type])->log('پشتیبان‌گیری دستی ناموفق بود');

            return;
        }

        activity('backups')->causedBy($causer)->event('backup_created')->withProperties(['type' => $this->type])->log('پشتیبان‌گیری دستی انجام شد');
    }
}
