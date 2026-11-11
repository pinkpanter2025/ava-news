<?php

namespace App\Console\Commands;

use App\Models\ImportMapEntry;
use App\Models\News;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * فهرست خبرهای «واردشده از بکاپ» که عکس شاخص ندارند یا فایل عکسشان گم/خراب است (بدون هیچ درخواست شبکه).
 * دلیل «بدون عکس» از نتیجه‌ی ava:fetch-old-images در import_map.meta خوانده می‌شود.
 */
class AuditNewsImagesCommand extends Command
{
    protected $signature = 'ava:audit-news-images {--json= : مسیر فایل خروجی JSON}';

    protected $description = 'List imported news without a feature image or with a missing/corrupt image file';

    /** فایل کوچک‌تر از این بایت خراب حساب می‌شود */
    private const MIN_BYTES = 200;

    public function handle(): int
    {
        $disk = Storage::disk('public');
        $rows = [];

        // cursor: ستون meta (JSON) هنگام مرتب‌سازی دسته‌ای MySQL را با «Out of sort memory» می‌اندازد
        $buffer = [];
        foreach (ImportMapEntry::query()->where('entity', 'news')->where('created', true)->cursor() as $entry) {
            $buffer[] = $entry;
            if (count($buffer) >= 500) {
                array_push($rows, ...$this->inspect($buffer, $disk));
                $buffer = [];
            }
        }
        array_push($rows, ...$this->inspect($buffer, $disk));

        $this->table(['شناسه', 'تیتر', 'آدرس عکس منبع', 'دلیل'], array_map(fn (array $row): array => [$row['id'], mb_substr((string) $row['title'], 0, 40), mb_substr($row['image'], 0, 70), $row['reason']], $rows));
        $this->info('تعداد: '.count($rows));

        if (is_string($this->option('json')) && $this->option('json') !== '') {
            file_put_contents((string) $this->option('json'), json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<ImportMapEntry>  $entries
     * @return list<array{id: int, title: string|null, image: string, reason: string}>
     */
    private function inspect(array $entries, Filesystem $disk): array
    {
        $news = News::query()->withTrashed()->whereIn('id', array_map(fn (ImportMapEntry $e): int => $e->target_id, $entries))->with('featuredMedia')->get()->keyBy('id');
        $rows = [];

        foreach ($entries as $entry) {
            $item = $news->get($entry->target_id);
            $meta = (array) $entry->meta;
            $reason = $this->reason($item, $meta, $disk);

            if ($reason !== null) {
                $rows[] = ['id' => $entry->target_id, 'title' => $item?->getTranslation('title', 'fa'), 'image' => (string) ($meta['image'] ?? ''), 'reason' => $reason];
            }
        }

        return $rows;
    }

    /** @param  array<string, mixed>  $meta */
    private function reason(?News $news, array $meta, Filesystem $disk): ?string
    {
        if ($news === null) {
            return 'خبر پاک شده';
        }
        if ($news->featured_media_id === null) {
            return 'بدون عکس: '.($meta['reason'] ?? $meta['status'] ?? 'هنوز گرفته نشده');
        }
        if ($news->featuredMedia === null) {
            return 'رکورد رسانه گم است';
        }

        foreach ([$news->featuredMedia->path, $news->featuredMedia->pathForSize('medium'), $news->featuredMedia->pathForSize('thumb')] as $path) {
            if (! $disk->exists($path)) {
                return 'فایل گم است: '.$path;
            }
            if ($disk->size($path) < self::MIN_BYTES) {
                return 'فایل خراب است (حجم کم): '.$path;
            }
        }

        return null;
    }
}
