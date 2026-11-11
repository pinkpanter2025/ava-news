<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupCatalog;
use App\Services\Backup\SiteBackupBuilder;
use Illuminate\Console\Command;
use Throwable;

/**
 * پشتیبان‌گیری: --type=full (پیش‌فرض: دیتابیس + همه‌ی فایل‌ها) یا --type=db (فقط دیتابیس، سبک).
 * بعد از ساخت، سلامت پشتیبان بررسی می‌شود و نتیجه کنار آن ذخیره می‌شود.
 */
class BackupCommand extends Command
{
    protected $signature = 'ava:backup {--type=full : full، db (فقط دیتابیس) یا diff (تغییرات نسبت به آخرین کامل)}';

    protected $description = 'Create a full (database + uploaded files) or database-only backup with manifest and health check';

    public function handle(SiteBackupBuilder $builder, BackupCatalog $catalog): int
    {
        $type = (string) $this->option('type');
        if (! in_array($type, [SiteBackupBuilder::TYPE_FULL, SiteBackupBuilder::TYPE_DB, SiteBackupBuilder::TYPE_DIFF], true)) {
            $this->error('نوع باید full، db یا diff باشد.');

            return self::INVALID;
        }

        $started = microtime(true);

        try {
            $name = $builder->build($type);
        } catch (Throwable $exception) {
            report($exception);
            $this->error('پشتیبان ساخته نشد: '.$exception->getMessage());

            return self::FAILURE;
        }

        $set = $catalog->find($name);
        $this->info('پشتیبان ساخته شد: '.$name);
        $this->line('حجم: '.number_format(((int) ($set['size'] ?? 0)) / 1048576, 2).' مگابایت، '.count((array) ($set['parts'] ?? [])).' تکه، مدت: '.round(microtime(true) - $started, 1).' ثانیه');
        $this->line('سلامت: '.($set['health'] ?? '?'));

        foreach ((array) ($set['problems'] ?? []) as $problem) {
            $this->warn('  - '.$problem);
        }

        return ($set['health'] ?? '') === BackupCatalog::HEALTHY ? self::SUCCESS : self::FAILURE;
    }
}
