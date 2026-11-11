<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\Storage;

/**
 * نگهداری پشتیبان‌ها: از هر نوع فقط جدیدترین‌ها می‌مانند (پیش‌فرض ۷ دیتابیسِ روزانه، ۴ کامل هفتگی، ۳ ایمنی).
 * پشتیبان قدیمی (بدون فهرست) هرگز خودکار پاک نمی‌شود. از هر نوع دست‌کم یکی می‌ماند.
 * فقط فایل‌های پشتیبان پاک می‌شود، نه فایل‌های آپلودی سایت.
 */
class BackupRetention
{
    public function __construct(private readonly BackupCatalog $catalog) {}

    /**
     * @return list<string> نام پشتیبان‌های پاک‌شده (یا در dry-run: آنهایی که پاک می‌شدند)
     */
    public function clean(bool $dryRun = false): array
    {
        $schedule = app(BackupSchedule::class);
        // کامل و دیتابیس: طبق تنظیم پنل (تعداد یا روز)؛ ایمنی همیشه بر اساس تعداد در config
        $policies = [
            SiteBackupBuilder::TYPE_DB => $schedule->job(SiteBackupBuilder::TYPE_DB),
            SiteBackupBuilder::TYPE_FULL => $schedule->job(SiteBackupBuilder::TYPE_FULL),
            SiteBackupBuilder::TYPE_SAFETY => ['keep_mode' => BackupSchedule::KEEP_COUNT, 'keep_count' => (int) config('ava-backup.keep_safety')],
        ];

        $deleted = [];

        foreach ($policies as $type => $policy) {
            $sets = array_values(array_filter($this->catalog->all(), fn (array $set): bool => ! $set['legacy'] && $set['type'] === $type));

            // جدیدترین‌ها اول است؛ از هر نوع دست‌کم یکی می‌ماند
            // به روز: جدیدترین همیشه می‌ماند و بقیه فقط اگر از مدت نگهداری قدیمی‌ترند پاک می‌شوند
            $excess = $policy['keep_mode'] === BackupSchedule::KEEP_DAYS
                ? array_values(array_filter(array_slice($sets, 1), fn (array $set): bool => $set['created_at']->lt(now()->subDays((int) $policy['keep_days']))))
                : array_slice($sets, max(1, (int) $policy['keep_count']));

            foreach ($excess as $set) {
                $deleted[] = $set['name'];

                if (! $dryRun) {
                    foreach ($this->catalog->filesOf($set['name']) as $path) {
                        Storage::disk(BackupCatalog::DISK)->delete($path);
                    }
                }
            }
        }

        return $deleted;
    }
}
