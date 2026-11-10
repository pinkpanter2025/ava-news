<?php

namespace App\Services\Backup;

use App\Models\User;
use App\Services\AdminActionException;
use App\Services\System\CacheMaintenance;
use Closure;
use Throwable;

/**
 * بازگردانی از یک پشتیبان، با حفاظت کامل:
 * ۱) نام باید در فهرست پشتیبان‌ها باشد؛ ۲) اول یک پشتیبان ایمنی تازه ساخته می‌شود (نشد = هیچ کاری نمی‌کنیم)؛
 * ۳) اگر بازگردانی خراب شد، از همان پشتیبان ایمنی برمی‌گردیم؛ ۴) لاگ فعالیت «بعد از» کار نوشته می‌شود،
 * چون خود بازگردانی جدول activity_log را هم با نسخه‌ی قدیمی جایگزین می‌کند.
 *
 * پشتیبان جدید (دارای فهرست): دیتابیس + همه‌ی فایل‌ها + کارهای بعد از بازگردانی + گزارش نهایی.
 * پشتیبان قدیمی (بدون فهرست): فقط دیتابیس، مثل قبل.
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
        private readonly SiteRestorer $site,
    ) {}

    public static function isConfirmed(string $typed): bool
    {
        return trim($typed) === self::CONFIRM_WORD;
    }

    /**
     * @param  bool  $safety  false فقط روی سرور خالی (چیزی برای حفظ نیست)
     * @param  Closure(string): void|null  $progress
     * @return array<string, mixed>|null گزارش نهایی (برای پشتیبان قدیمی null)
     *
     * @throws AdminActionException پیام فارسی برای کاربر؛ خطاهای فنی در لاگ سرور می‌مانند
     */
    public function restore(string $name, ?int $userId, bool $safety = true, ?Closure $progress = null): ?array
    {
        $set = $this->catalog->find($name);
        if ($set === null) {
            $this->log($userId, 'restore_rejected', 'درخواست بازگردانی رد شد: پشتیبان پیدا نشد', ['reason' => 'unknown_backup']);

            throw new AdminActionException('این پشتیبان پیدا نشد.');
        }

        if (! $set['legacy'] && $set['health'] === BackupCatalog::DAMAGED) {
            $this->log($userId, 'restore_rejected', 'درخواست بازگردانی رد شد: پشتیبان خراب است', ['backup' => $name]);

            throw new AdminActionException('این پشتیبان خراب است و بازگردانی انجام نشد. پشتیبان سالم دیگری انتخاب کنید.');
        }

        $safetyName = $safety ? $this->createSafetyBackup($name, $userId) : null;

        try {
            $report = $set['legacy']
                ? $this->restoreLegacy($name)
                : $this->site->restore($name, null, $progress);
        } catch (Throwable $exception) {
            report($exception);

            $rolledBack = $safetyName !== null && $this->rollback($safetyName);
            $this->log($userId, 'restore_failed', 'بازگردانی ناموفق بود', ['backup' => $name, 'safety_backup' => $safetyName, 'rolled_back' => $rolledBack]);

            throw new AdminActionException($rolledBack
                ? 'بازگردانی انجام نشد و اطلاعات به حالت قبل از شروع برگشت.'
                : 'بازگردانی انجام نشد و برگرداندن خودکار هم موفق نبود. فوراً با پشتیبان فنی تماس بگیرید'.($safetyName !== null ? '؛ پشتیبان ایمنی ('.$safetyName.') موجود است.' : '.'));
        }

        $this->log($userId, 'restore_succeeded', $set['legacy'] ? 'دیتابیس از پشتیبان بازگردانی شد' : 'سایت (دیتابیس و فایل‌ها) از پشتیبان بازگردانی شد', [
            'backup' => $name,
            'safety_backup' => $safetyName,
            'news' => $report['news'] ?? null,
            'media' => $report['media'] ?? null,
            'files_restored' => $report['files']['restored'] ?? null,
            'files_failed' => isset($report['files']['failed']) ? count($report['files']['failed']) : null,
            'news_missing_images' => $report['missing_news_images']['count'] ?? null,
        ]);

        return $report;
    }

    private function restoreLegacy(string $name): null
    {
        $this->restorer->restore($this->catalog->absolutePath($name));
        $this->caches->clearApplicationCache();

        return null;
    }

    /** @return string نام پشتیبان ایمنی تازه */
    private function createSafetyBackup(string $name, ?int $userId): string
    {
        $before = $this->catalog->names();

        try {
            $this->executor->run(SiteBackupBuilder::TYPE_SAFETY);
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
            $set = $this->catalog->find($safety);

            if ($set !== null && ! $set['legacy']) {
                $this->site->restore($safety);
            } else {
                $this->restorer->restore($this->catalog->absolutePath($safety));
            }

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
