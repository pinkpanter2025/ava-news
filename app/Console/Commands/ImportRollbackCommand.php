<?php

namespace App\Console\Commands;

use App\Models\ImportBatch;
use App\Services\Import\ImportRollback;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * برگرداندن یک ورود: فقط داده‌ای که همان دسته ساخته پاک می‌شود (فایل‌های رسانه هرگز).
 */
class ImportRollbackCommand extends Command
{
    protected $signature = 'ava:import-rollback
        {batch : شناسه‌ی دسته‌ی ورود (در پایان ava:import-sqlite چاپ می‌شود)}
        {--dry-run : فقط شمار چیزهایی که پاک می‌شد}
        {--force : بدون پرسش تأیید}';

    protected $description = 'Roll back one import batch (deletes only data created by that batch)';

    public function handle(ImportRollback $rollback): int
    {
        $batch = ImportBatch::query()->find((int) $this->argument('batch'));
        if ($batch === null) {
            $this->error('دسته‌ی ورودی با این شناسه نیست.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        if (! $dry && ! $this->option('force') && ! $this->confirm('همه‌ی داده‌ای که ورود '.$batch->id.' ساخته پاک شود؟ (فایل رسانه‌ها می‌ماند)')) {
            $this->warn('لغو شد.');

            return self::SUCCESS;
        }

        try {
            $result = $rollback->run($batch, $dry);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $labels = ['redirect' => 'ریدایرکت', 'comment' => 'نظر', 'news' => 'خبر', 'tag' => 'برچسب', 'page' => 'صفحه', 'category' => 'دسته', 'user' => 'نویسنده'];
        $this->table([$dry ? 'نوع (می‌شد پاک شود)' : 'نوع (پاک شد)', 'تعداد'], array_map(fn (string $key, string $label): array => [$label, $result[$key] ?? 0], array_keys($labels), $labels));

        return self::SUCCESS;
    }
}
