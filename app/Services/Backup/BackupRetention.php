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
        $limits = [
            SiteBackupBuilder::TYPE_DB => (int) config('ava-backup.keep_daily'),
            SiteBackupBuilder::TYPE_FULL => (int) config('ava-backup.keep_weekly'),
            SiteBackupBuilder::TYPE_SAFETY => (int) config('ava-backup.keep_safety'),
        ];

        $deleted = [];

        foreach ($limits as $type => $keep) {
            $sets = array_values(array_filter($this->catalog->all(), fn (array $set): bool => ! $set['legacy'] && $set['type'] === $type));

            // جدیدترین‌ها اول است؛ از هر نوع دست‌کم یکی می‌ماند
            foreach (array_slice($sets, max(1, $keep)) as $set) {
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
