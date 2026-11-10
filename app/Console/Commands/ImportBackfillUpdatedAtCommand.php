<?php

namespace App\Console\Commands;

use App\Models\ImportMapEntry;
use App\Models\News;
use App\Services\Import\ImportText;
use App\Services\Import\SqliteBackupSource;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * پر کردن «زمان ویرایش محتوایی» (content_updated_at) خبرهای واردشده از بکاپ، از زمان ویرایش خود منبع.
 * چرا: ورودهای قبلی فقط updated_at را از منبع گذاشتند و بعداً ذخیره‌ی خبر (مثلاً وصل شدن عکس) آن را عوض کرد.
 * فقط خبر منتشرشده‌ای که مقدارش خالی است و ویرایش منبع بیش از ۱۰ دقیقه بعد از انتشار بوده؛ اجرای دوباره بی‌اثر است.
 */
class ImportBackfillUpdatedAtCommand extends Command
{
    protected $signature = 'ava:import-backfill-updated-at {--source= : فایل بکاپ sqlite3} {--dry-run : فقط شمارش}';

    protected $description = 'Backfill content_updated_at of imported news from the source edit time';

    public function handle(): int
    {
        try {
            $source = SqliteBackupSource::open((string) $this->option('source'));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $changed = 0;

        try {
            ImportMapEntry::query()->where('entity', 'news')->where('created', true)->select('id', 'source_key', 'target_id')->chunkById(200, function ($entries) use ($source, &$changed): void {
                $keys = array_values(array_map('strval', $entries->pluck('source_key')->all()));
                $rows = [];
                foreach ($source->all('SELECT id, status, updated_at FROM articles WHERE id IN ('.implode(',', array_fill(0, count($keys), '?')).')', $keys) as $row) {
                    $rows[(string) $row['id']] = $row;
                }

                foreach ($entries as $entry) {
                    $row = $rows[$entry->source_key] ?? null;
                    $news = $row === null ? null : News::query()->withTrashed()->select('id', 'published_at', 'content_updated_at')->find($entry->target_id);
                    $updated = $row === null ? null : ImportText::date((string) $row['updated_at']);

                    if ($news === null || $updated === null || $news->content_updated_at !== null || $news->published_at === null || ($row['status'] ?? '') !== 'published'
                        || ! $updated->gt($news->published_at->copy()->addMinutes(10))) {
                        continue;
                    }

                    $changed++;
                    $this->option('dry-run') || News::query()->whereKey($news->id)->toBase()->update(['content_updated_at' => $updated]);
                }
            });
        } finally {
            $source->close();
        }

        $this->info(($this->option('dry-run') ? 'قابل تغییر: ' : 'تغییر کرد: ').$changed);

        return self::SUCCESS;
    }
}
