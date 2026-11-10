<?php

namespace App\Console\Commands;

use App\Services\Import\BackupImporter;
use App\Services\Import\ImportOptions;
use App\Services\Import\ImportReport;
use App\Services\Import\SqliteBackupSource;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * ورود داده از فایل بکاپ sqlite3 (خبر، دسته، برچسب، نویسنده، نظر، صفحه‌ی ثابت، تصویر).
 * --dry-run فقط گزارش می‌دهد و هیچ‌چیز نمی‌نویسد. اجرای دوباره چیزی را تکرار نمی‌کند.
 * فایل بکاپ هرگز باز نمی‌شود؛ روی یک کپی موقت کار می‌شود.
 */
class ImportSqliteCommand extends Command
{
    protected $signature = 'ava:import-sqlite
        {path : مسیر فایل sqlite3 (معمولاً storage/app/import/...)}
        {--dry-run : فقط گزارش، بدون نوشتن}
        {--limit= : فقط این تعداد خبر اول}
        {--batch-size=100 : تعداد خبر در هر تراکنش}
        {--uploads= : پوشه‌ی uploads بکاپ برای تصویرها (مسیرهای /uploads/... داخل آن)}
        {--old-path= : الگوی آدرس قدیمی خبر برای ریدایرکت ۳۰۱ (جای نامک: slug داخل آکولاد؛ پیش‌فرض خالی = ریدایرکت مسیر ساخته نشود)}';

    protected $description = 'Import news, categories, tags, comments and pages from a sqlite3 backup (repeatable, with --dry-run)';

    public function handle(BackupImporter $importer): int
    {
        $uploads = $this->option('uploads');
        $limit = $this->option('limit');

        if (is_string($uploads) && $uploads !== '' && ! is_dir($uploads)) {
            $this->error('پوشه‌ی uploads پیدا نشد.');

            return self::FAILURE;
        }

        $options = new ImportOptions(
            dryRun: (bool) $this->option('dry-run'),
            limit: is_numeric($limit) ? (int) $limit : null,
            batchSize: max(1, (int) $this->option('batch-size')),
            uploadsDir: is_string($uploads) && $uploads !== '' ? $uploads : null,
            // آکولاد داخل signature کنسول معنی خاص دارد؛ پیش‌فرض خالی = بدون ریدایرکت مسیر (آدرس واقعی /?article={شناسه} است)
            oldPath: is_string($this->option('old-path')) ? $this->option('old-path') : '',
        );

        try {
            $source = SqliteBackupSource::open((string) $this->argument('path'));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(($options->dryRun ? '[dry-run] ' : '').'فایل: '.$source->name.' (sha256 '.substr($source->hash, 0, 12).'…)');

        try {
            $report = $importer->run($source, $options, fn (string $message) => $this->line($message));
        } finally {
            $source->close();
        }

        $this->printReport($report);

        if ($importer->batchId() !== null) {
            $this->newLine();
            $this->info('دسته‌ی ورود: '.$importer->batchId().'  ← برگرداندن: php artisan ava:import-rollback '.$importer->batchId());
            $this->line('بعد از ورود: php artisan scout:import "App\Models\News" و ساخت دوباره‌ی کش/نقشه‌ی سایت.');
        } else {
            $this->newLine();
            $this->warn('dry-run بود؛ چیزی نوشته نشد.');
        }

        return self::SUCCESS;
    }

    private function printReport(ImportReport $report): void
    {
        $labels = ['category' => 'دسته', 'user' => 'نویسنده', 'tag' => 'برچسب', 'news' => 'خبر', 'media' => 'تصویر شاخص', 'body_image' => 'تصویر داخل متن', 'comment' => 'نظر', 'page' => 'صفحه', 'redirect' => 'ریدایرکت'];
        $rows = [];
        foreach ($labels as $entity => $label) {
            $row = $report->counts()[$entity] ?? null;
            if ($row !== null) {
                $rows[] = [$label, $row['source'], $row['imported'], $row['matched'], $row['skipped'], $row['rejected']];
            }
        }
        $this->table(['نوع', 'منبع', 'واردشده', 'نگاشت‌شده', 'نادیده', 'ردشده/خطا'], $rows);

        foreach ($report->reasons() as $entity => $reasons) {
            foreach ($reasons as $reason => $count) {
                $this->line('  '.($labels[$entity] ?? $entity).': '.$reason.' = '.$count);
            }
        }
        foreach ($report->notes() as $note => $count) {
            $this->line('  * '.$note.' = '.$count);
        }
    }
}
