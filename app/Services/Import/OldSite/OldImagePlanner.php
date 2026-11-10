<?php

namespace App\Services\Import\OldSite;

use App\Models\ImportMapEntry;
use App\Models\News;
use App\Services\Import\SqliteBackupSource;

/**
 * برنامه‌ریزی دانلود عکس: برای هر خبر واردشده آدرس واقعی صفحه‌اش در سایت قبلی و مسیر عکس (از فایل بکاپ) را در meta جدول نگاشت ورود
 * ذخیره می‌کند و می‌گوید کدام خبرها هنوز منتظر دانلودند.
 *
 * آدرس واقعی خبر در bartarnews.com از نوع «/?article={شناسه}» است (سایت تک‌صفحه‌ای و شناسه‌ی منبع همان شناسه‌ی آدرس است).
 * خبرِ تمام‌شده (دانلودشده، رد‌شده یا ناموفق دائمی) دوباره برنامه‌ریزی نمی‌شود.
 */
class OldImagePlanner
{
    public function __construct(private readonly OldImageFetcher $fetcher) {}

    /**
     * @param  bool  $retryFailed  خبرهای ناموفق قبلی هم دوباره امتحان شوند
     * @param  bool  $persist  false (dry-run): چیزی در دیتابیس نوشته نمی‌شود
     * @return array{pending: list<int>, counts: array<string, int>, samples: list<string>}
     */
    public function plan(SqliteBackupSource $source, ?int $limit, bool $retryFailed = false, bool $persist = true): array
    {
        $counts = ['entries' => 0, 'pending' => 0, 'finished' => 0, 'no_image' => 0, 'external_domain' => 0, 'already_has_image' => 0, 'body_images' => 0];
        $pending = [];
        $samples = [];

        ImportMapEntry::query()->where('entity', 'news')->where('created', true)->orderBy('id')->chunkById(200, function ($entries) use ($source, $limit, $retryFailed, $persist, &$counts, &$pending, &$samples): bool {
            $rows = $this->sourceRows($source, array_values(array_map('strval', $entries->pluck('source_key')->all())));
            $newsWithImage = News::query()->withTrashed()->whereIn('id', $entries->pluck('target_id'))->whereNotNull('featured_media_id')->pluck('id')->flip();

            foreach ($entries as $entry) {
                $counts['entries']++;

                if (OldImageFetcher::isFinished($entry) && ! ($retryFailed && ($entry->meta['status'] ?? '') === OldImageFetcher::FAILED)) {
                    $counts['finished']++;

                    continue;
                }

                $meta = $this->metaFor($entry, $rows[$entry->source_key] ?? null, isset($newsWithImage[$entry->target_id]), $counts);
                if ($persist) {
                    $entry->meta = $meta;
                    $entry->save();
                }

                if (($meta['status'] ?? '') === OldImageFetcher::PENDING && ($limit === null || count($pending) < $limit)) {
                    $pending[] = $entry->id;
                    count($samples) < 3 && $samples[] = (string) $meta['url'];
                }
            }

            return $limit === null || count($pending) < $limit;
        });

        $counts['pending'] = count($pending);

        return ['pending' => $pending, 'counts' => $counts, 'samples' => $samples];
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, array<string, mixed>>
     */
    private function sourceRows(SqliteBackupSource $source, array $keys): array
    {
        $rows = [];
        $marks = implode(',', array_fill(0, count($keys), '?'));

        foreach ($source->all("SELECT id, image, status, content FROM articles WHERE id IN ({$marks})", $keys) as $row) {
            $rows[(string) $row['id']] = $row;
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>|null  $row
     * @param  array<string, int>  $counts
     * @return array<string, mixed>
     */
    private function metaFor(ImportMapEntry $entry, ?array $row, bool $hasImage, array &$counts): array
    {
        $meta = (array) $entry->meta;
        $meta['url'] = str_replace('{id}', rawurlencode($entry->source_key), rtrim((string) config('ava-import.old_site.origin'), '/').(string) config('ava-import.old_site.article_url'));
        $meta['status'] = OldImageFetcher::PENDING;
        $meta['reason'] = null;
        unset($meta['finished_at']);

        if ($row === null) {
            return $this->skip($meta, 'not_in_source');
        }

        $meta['source_status'] = (string) $row['status'];
        $image = trim((string) ($row['image'] ?? ''));
        $meta['image'] = $image;

        if ($hasImage) {
            $counts['already_has_image']++;

            return $this->skip($meta, 'already_has_image');
        }
        if ($image === '') {
            $counts['no_image']++;

            return $this->skip($meta, 'no_image');
        }
        if ($this->fetcher->absolute($image) === null) {
            $counts['external_domain']++;

            return $this->skip($meta, 'external_domain_or_invalid');
        }

        $bodyImages = $this->ownBodyImages((string) ($row['content'] ?? ''));
        if ($bodyImages !== []) {
            $counts['body_images'] += count($bodyImages);
            $meta['body_images'] = $bodyImages;
            $meta['content'] = (string) $row['content'];
        }

        return $meta;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function skip(array $meta, string $reason): array
    {
        $meta['status'] = OldImageFetcher::SKIPPED;
        $meta['reason'] = $reason;
        $meta['finished_at'] = now()->toIso8601String();

        return $meta;
    }

    /**
     * عکس‌های داخل متن که از دامنه‌ی سایت قبلی (یا نسبی /uploads/) بودند.
     *
     * @return list<string>
     */
    private function ownBodyImages(string $html): array
    {
        preg_match_all('/<img\b[^>]*\bsrc="([^"]+)"/i', $html, $matches);

        return array_values(array_unique(array_filter($matches[1], fn (string $src): bool => $this->fetcher->absolute($src) !== null)));
    }
}
