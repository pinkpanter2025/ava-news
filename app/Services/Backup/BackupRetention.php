<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\Storage;

/**
 * نگهداری پشتیبان‌ها طبق تنظیم پنل (به تعداد یا به روز)؛ از هر نوع دست‌کم جدیدترین می‌ماند.
 * پشتیبان قدیمی (بدون فهرست) هرگز خودکار پاک نمی‌شود. فقط فایل‌های پشتیبان پاک می‌شود، نه فایل‌های آپلودی سایت.
 *
 * زنجیره‌ی «کامل + تغییرات»: تغییرات روزانه (diff) به کامل پایه‌اش وابسته است، پس
 * - کامل‌ها طبق سیاست «کامل» نگه داشته می‌شوند و تغییرات هر کامل جزو همان زنجیره است؛
 * - کاملی که تغییراتِ نگه‌داشته‌شده به آن وابسته است هرگز تنها پاک نمی‌شود؛
 * - پاک‌سازی همیشه کل زنجیره را با هم پاک می‌کند (اول تغییرات، بعد کامل)؛ تغییراتِ بی‌پایه هم پاک می‌شود.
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
        $sets = array_values(array_filter($this->catalog->all(), fn (array $set): bool => ! $set['legacy']));

        $victims = [];

        // فقط دیتابیس و ایمنی: مستقل
        $victims = [
            ...$this->excess($sets, SiteBackupBuilder::TYPE_DB, $schedule->job(SiteBackupBuilder::TYPE_DB)),
            ...$this->excess($sets, SiteBackupBuilder::TYPE_SAFETY, ['keep_mode' => BackupSchedule::KEEP_COUNT, 'keep_count' => (int) config('ava-backup.keep_safety')]),
        ];

        // کامل + تغییرات: کل زنجیره‌ی کاملِ اضافه
        $fullVictims = $this->excess($sets, SiteBackupBuilder::TYPE_FULL, $schedule->job(SiteBackupBuilder::TYPE_FULL));
        $existingFulls = array_column(array_filter($sets, fn (array $set): bool => $set['type'] === SiteBackupBuilder::TYPE_FULL), 'name');

        foreach ($sets as $set) {
            if ($set['type'] !== SiteBackupBuilder::TYPE_DIFF) {
                continue;
            }

            $base = (string) $set['base'];
            // پایه‌اش پاک می‌شود یا از قبل نیست (بی‌پایه)
            if (in_array($base, $fullVictims, true) || ! in_array($base, $existingFulls, true)) {
                $victims[] = $set['name'];
            }
        }

        // ترتیب پاک‌کردن: اول وابسته‌ها (تغییرات)، بعد کامل‌ها؛ اگر وسط کار قطع شود هیچ تغییراتی بی‌پایه نمی‌ماند
        $victims = [...array_values(array_diff($victims, $fullVictims)), ...$fullVictims];

        $deleted = [];
        foreach (array_unique($victims) as $name) {
            $deleted[] = $name;

            if (! $dryRun) {
                foreach ($this->catalog->filesOf($name) as $path) {
                    Storage::disk(BackupCatalog::DISK)->delete($path);
                }
            }
        }

        return $deleted;
    }

    /**
     * @param  list<array<string, mixed>>  $sets  جدیدترین اول
     * @param  array<string, mixed>  $policy  keep_mode و keep_count یا keep_days
     * @return list<string>
     */
    private function excess(array $sets, string $type, array $policy): array
    {
        $ofType = array_values(array_filter($sets, fn (array $set): bool => $set['type'] === $type));

        // جدیدترین همیشه می‌ماند: به روز فقط قدیمی‌تر از مدت پاک می‌شود، به تعداد فقط بیشتر از سقف
        $excess = $policy['keep_mode'] === BackupSchedule::KEEP_DAYS
            ? array_filter(array_slice($ofType, 1), fn (array $set): bool => $set['created_at']->lt(now()->subDays((int) $policy['keep_days'])))
            : array_slice($ofType, max(1, (int) $policy['keep_count']));

        return array_values(array_map(fn (array $set): string => (string) $set['name'], $excess));
    }
}
