<?php

namespace App\Console\Commands;

use App\Services\AdminActionException;
use App\Services\Backup\BackupCatalog;
use App\Services\Backup\BackupIngest;
use App\Services\Backup\RestoreService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * بازگردانی کل سایت (دیتابیس + همه‌ی فایل‌ها) از یک فایل پشتیبان، با یک دستور؛ مخصوص سرور جدید.
 * مسیر می‌تواند نام یک پشتیبان داخل فهرست یا مسیر فایل zip (یا یکی از تکه‌هایش) باشد.
 */
class RestoreSiteCommand extends Command
{
    protected $signature = 'ava:restore-site
        {path : نام پشتیبان یا مسیر فایل zip}
        {--force : بدون پرسش تأیید}
        {--no-safety : پشتیبان ایمنی از وضع فعلی نگیر (روی سرور خالی خودکار است)}
        {--no-migrate : migrate اجرا نشود}
        {--root= : ریشه‌ی نوشتن فایل‌ها (پیش‌فرض storage/app؛ برای آزمایش روی پوشه‌ی جدا)}';

    protected $description = 'Restore the whole site (database + all uploaded files) from a backup file, e.g. on a new server';

    public function handle(BackupCatalog $catalog, BackupIngest $ingest, RestoreService $restore): int
    {
        $input = (string) $this->argument('path');

        try {
            $name = $catalog->exists($input) ? $input : $ingest->register($input);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->warn('هشدار: بازگردانی دیتابیس و فایل‌های فعلی را با محتوای پشتیبان «'.$name.'» جایگزین می‌کند.');

        if (! $this->option('force') && ! $this->confirm('ادامه می‌دهید؟')) {
            $this->line('لغو شد.');

            return self::SUCCESS;
        }

        // روی سرور خالی (جدول خبر نیست) چیزی برای حفظ نیست و پشتیبان ایمنی بی‌معنی است
        $safety = ! $this->option('no-safety') && $this->hasData();

        if (is_string($this->option('root')) && $this->option('root') !== '') {
            config(['ava-backup.restore_root' => (string) $this->option('root')]);
        }

        try {
            $report = $restore->restore($name, null, $safety, fn (string $message) => $this->line($message));
        } catch (AdminActionException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if (! $this->option('no-migrate')) {
            $this->line('اجرای migrate (فقط افزودن، بدون پاک کردن داده)...');
            try {
                Artisan::call('migrate', ['--force' => true]);
            } catch (Throwable $exception) {
                $this->warn('migrate انجام نشد: '.$exception->getMessage());
            }
        }

        $this->printReport($report);

        return self::SUCCESS;
    }

    private function hasData(): bool
    {
        try {
            return Schema::hasTable('news');
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array<string, mixed>|null $report */
    private function printReport(?array $report): void
    {
        if ($report === null) {
            $this->info('دیتابیس بازگردانده شد (پشتیبان قدیمی؛ فایل‌ها در آن نبود).');

            return;
        }

        $files = (array) ($report['files'] ?? []);
        $this->newLine();
        $this->info('گزارش بازگردانی');
        $this->table(['مورد', 'مقدار'], [
            ['پشتیبان', (string) $report['backup']],
            ['مدت (ثانیه)', (string) $report['duration_seconds']],
            ['تعداد خبر', (string) $report['news']],
            ['تعداد رسانه', (string) $report['media']],
            ['فایل بازگردانده‌شده', (string) ($files['restored'] ?? 0)],
            ['فایل بدون تغییر (هم‌هش)', (string) ($files['skipped_same'] ?? 0)],
            ['فایل ناموفق', (string) count((array) ($files['failed'] ?? []))],
            ['خبر با تصویر پیدا‌نشده', (string) ($report['missing_news_images']['count'] ?? 0)],
            ['ساخت دوباره‌ی WebP در صف', (string) ($report['regeneration_queued'] ?? 0)],
            ['جدول با شمار ردیف متفاوت', (string) count((array) ($report['tables_mismatch'] ?? []))],
        ]);

        foreach ((array) ($report['post_tasks'] ?? []) as $task => $state) {
            $this->line('  '.$task.': '.$state);
        }
        foreach (array_slice((array) ($files['failed'] ?? []), 0, 10) as $failed) {
            $this->warn('  فایل ناموفق: '.$failed);
        }
        if ((array) ($report['missing_news_images']['ids'] ?? []) !== []) {
            $this->warn('  شناسه‌ی خبرهای بدون فایل تصویر (حداکثر ۵۰): '.implode(', ', (array) $report['missing_news_images']['ids']));
        }
    }
}
