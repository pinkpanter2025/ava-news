<?php

namespace App\Services\Backup;

use App\Models\User;
use App\Services\AdminActionException;
use App\Services\System\CacheMaintenance;
use Throwable;

/**
 * بازگردانی دیتابیس از یک پشتیبان، با حفاظت کامل:
 * ۱) نام باید در فهرست پشتیبان‌ها باشد؛ ۲) اول یک پشتیبان ایمنی تازه ساخته می‌شود (نشد = هیچ کاری نمی‌کنیم)؛
 * ۳) اگر بازگردانی خراب شد، از همان پشتیبان ایمنی برمی‌گردیم؛ ۴) لاگ فعالیت «بعد از» کار نوشته می‌شود،
 * چون خود بازگردانی جدول activity_log را هم با نسخه‌ی قدیمی جایگزین می‌کند.
 */
class RestoreService
{
    /** کلمه‌ای که کاربر باید عیناً تایپ کند */
    public const CONFIRM_WORD = 'بازگردانی';

    public function __construct(
        private readonly BackupCatalog $catalog,
        private readonly BackupExecutor $executor,
        private readonly DatabaseRestorer $restorer,
        private readonly CacheMaintenance $caches,
    ) {}

    public static function isConfirmed(string $typed): bool
    {
        return trim($typed) === self::CONFIRM_WORD;
    }

    /**
     * @throws AdminActionException پیام فارسی برای کاربر؛ خطاهای فنی در لاگ سرور می‌مانند
     */
    public function restore(string $name, ?int $userId): void
    {
        if (! $this->catalog->exists($name)) {
            $this->log($userId, 'restore_rejected', 'درخواست بازگردانی رد شد: پشتیبان پیدا نشد', ['reason' => 'unknown_backup']);

            throw new AdminActionException('این پشتیبان پیدا نشد.');
        }

        $safety = $this->createSafetyBackup($name, $userId);

        try {
            $this->restorer->restore($this->catalog->absolutePath($name));
        } catch (Throwable $exception) {
            report($exception);

            $rolledBack = $this->rollback($safety);
            $this->log($userId, 'restore_failed', 'بازگردانی ناموفق بود', ['backup' => $name, 'safety_backup' => $safety, 'rolled_back' => $rolledBack]);

            throw new AdminActionException($rolledBack
                ? 'بازگردانی انجام نشد و اطلاعات به حالت قبل از شروع برگشت.'
                : 'بازگردانی انجام نشد و برگرداندن خودکار هم موفق نبود. فوراً با پشتیبان فنی تماس بگیرید؛ پشتیبان ایمنی ('.$safety.') موجود است.');
        }

        $this->caches->clearApplicationCache();
        $this->log($userId, 'restore_succeeded', 'دیتابیس از پشتیبان بازگردانی شد', ['backup' => $name, 'safety_backup' => $safety]);
    }

    /** @return string نام پشتیبان ایمنی تازه */
    private function createSafetyBackup(string $name, ?int $userId): string
    {
        $before = $this->catalog->names();

        try {
            $this->executor->run();
        } catch (Throwable $exception) {
            report($exception);
            $this->log($userId, 'restore_aborted', 'بازگردانی شروع نشد: پشتیبان ایمنی ساخته نشد', ['backup' => $name]);

            throw new AdminActionException('پشتیبان ایمنی ساخته نشد، پس بازگردانی انجام نشد و چیزی تغییر نکرد.');
        }

        $created = array_values(array_diff($this->catalog->names(), $before));

        if ($created === []) {
            $this->log($userId, 'restore_aborted', 'بازگردانی شروع نشد: پشتیبان ایمنی پیدا نشد', ['backup' => $name]);

            throw new AdminActionException('پشتیبان ایمنی ساخته نشد، پس بازگردانی انجام نشد و چیزی تغییر نکرد.');
        }

        return $created[0];
    }

    private function rollback(string $safety): bool
    {
        try {
            $this->restorer->restore($this->catalog->absolutePath($safety));

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /** @param  array<string, mixed>  $properties */
    private function log(?int $userId, string $event, string $message, array $properties): void
    {
        $activity = activity('backups')->event($event)->withProperties($properties);

        if ($userId !== null) {
            $activity->causedBy(User::query()->find($userId));
        }

        $activity->log($message);
    }
}
