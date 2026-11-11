<?php

namespace App\Services\Backup;

use App\Models\Media;
use App\Models\News;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * بازگردانی کامل یک پشتیبان: دیتابیس + همه‌ی فایل‌ها با همان مسیرها، سپس کارهای بعد از بازگردانی و گزارش نهایی.
 *
 * قواعد ایمنی:
 * - پیش از دست زدن به چیزی، سلامت پشتیبان (هش همه‌ی فایل‌ها) بررسی می‌شود؛ خراب = هیچ تغییری.
 * - فایل‌ها با نام موقت نوشته، هش‌شان با فهرست سنجیده و بعد جابه‌جا می‌شوند؛ فایل موجودِ هم‌هش دوباره نوشته نمی‌شود.
 * - فایلی که الان روی دیسک هست و در پشتیبان نیست هرگز پاک نمی‌شود (قانون حفظ فایل‌های آپلودی).
 * - مسیر فایل داخل فهرست باید زیر یکی از پوشه‌های مجاز (config/ava-backup.php) باشد؛ ../ و مسیر مطلق رد می‌شود.
 */
class SiteRestorer
{
    /** جدول‌هایی که بعد از بازگردانی عمداً با دیتابیس پشتیبان یکی نیستند (کش، نشست، صف، لاگ) */
    private const VOLATILE_TABLES = ['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs', 'activity_log'];

    public function __construct(
        private readonly BackupCatalog $catalog,
        private readonly BackupVerifier $verifier,
        private readonly DatabaseRestorer $database,
        private readonly PostRestoreTasks $tasks,
    ) {}

    /**
     * @param  string|null  $root  ریشه‌ی نوشتن فایل‌ها (پیش‌فرض config('ava-backup.restore_root'))
     * @param  Closure(string): void|null  $progress
     * @return array<string, mixed> گزارش نهایی
     *
     * @throws RuntimeException
     */
    public function restore(string $name, ?string $root = null, ?Closure $progress = null): array
    {
        $started = microtime(true);
        $set = $this->catalog->find($name);
        if ($set === null) {
            throw new RuntimeException('این پشتیبان پیدا نشد.');
        }

        $root = rtrim($root ?? (string) config('ava-backup.restore_root'), '/\\');
        $say = $progress ?? static function (string $message): void {};

        if ($set['legacy']) {
            // پشتیبان قدیمی (بدون فهرست): فقط دیتابیس
            $say('پشتیبان قدیمی بدون فهرست؛ فقط دیتابیس بازگردانی می‌شود...');
            $this->database->restore($this->catalog->absolutePath($name));

            return $this->finish($name, 'legacy', $started, ['restored' => 0, 'skipped_same' => 0, 'failed' => [], 'bytes' => 0], [], $root, withFiles: false);
        }

        $say('بررسی سلامت پشتیبان...');
        $health = $this->verifier->verify($name);
        if ($health['status'] !== BackupCatalog::HEALTHY) {
            throw new RuntimeException('پشتیبان خراب است و بازگردانی انجام نشد: '.($health['problems'][0] ?? ''));
        }

        $manifest = $this->catalog->manifest($name);
        if ($manifest === null) {
            throw new RuntimeException('فهرست پشتیبان پیدا نشد.');
        }

        // «تغییرات»: اول کامل پایه (همه‌ی فایل‌ها)، بعد دیتابیس و فایل‌های همین تغییرات روی آن. checksum هر دو پیش‌تر سنجیده شده.
        $files = ['restored' => 0, 'skipped_same' => 0, 'failed' => [], 'bytes' => 0];
        $baseName = (string) ($manifest['base'] ?? '');
        $withFiles = (array) ($manifest['files'] ?? []) !== [];

        if ($baseName !== '') {
            $baseSet = $this->catalog->find($baseName);
            $baseManifest = $this->catalog->manifest($baseName);
            if ($baseSet === null || $baseManifest === null) {
                throw new RuntimeException('پشتیبان کامل پایه پیدا نشد.');
            }

            $say('بازگردانی فایل‌های کامل پایه ('.count((array) $baseManifest['files']).' فایل)...');
            $files = $this->mergeFileResults($files, $this->restoreFiles($baseName, $baseSet['parts'], $baseManifest, $root));
            $withFiles = $withFiles || (array) ($baseManifest['files'] ?? []) !== [];
        }

        $say('بازگردانی دیتابیس...');
        $this->database->restore($this->catalog->partPath($name, $set['parts'][0]));

        if ((array) ($manifest['files'] ?? []) !== []) {
            $say('بازگردانی فایل‌ها ('.count($manifest['files']).' فایل)...');
            $files = $this->mergeFileResults($files, $this->restoreFiles($name, $set['parts'], $manifest, $root));
        }

        $say('کارهای بعد از بازگردانی...');

        return $this->finish($name, (string) $set['type'], $started, $files, (array) ($manifest['database']['tables'] ?? []), $root, withFiles: $withFiles);
    }

    /**
     * @param  array{restored: int, skipped_same: int, failed: list<string>, bytes: int}  $a
     * @param  array{restored: int, skipped_same: int, failed: list<string>, bytes: int}  $b
     * @return array{restored: int, skipped_same: int, failed: list<string>, bytes: int}
     */
    private function mergeFileResults(array $a, array $b): array
    {
        return ['restored' => $a['restored'] + $b['restored'], 'skipped_same' => $a['skipped_same'] + $b['skipped_same'], 'failed' => [...$a['failed'], ...$b['failed']], 'bytes' => $a['bytes'] + $b['bytes']];
    }

    /**
     * @param  list<string>  $parts
     * @param  array<string, mixed>  $manifest
     * @return array{restored: int, skipped_same: int, failed: list<string>, bytes: int}
     */
    private function restoreFiles(string $name, array $parts, array $manifest, string $root): array
    {
        $result = ['restored' => 0, 'skipped_same' => 0, 'failed' => [], 'bytes' => 0];
        $allowed = array_map(fn ($prefix): string => rtrim((string) $prefix, '/').'/', array_keys((array) config('ava-backup.sources')));

        /** @var array<int, ZipArchive> $zips */
        $zips = [];

        try {
            foreach ((array) $manifest['files'] as $file) {
                $path = (string) ($file['path'] ?? '');

                if (! $this->isSafePath($path, $allowed)) {
                    $result['failed'][] = $path.' (مسیر مجاز نیست)';

                    continue;
                }

                $target = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);

                if (is_file($target) && filesize($target) === (int) $file['size'] && hash_file('sha256', $target) === $file['sha256']) {
                    $result['skipped_same']++;

                    continue;
                }

                $partIndex = (int) ($file['part'] ?? 1);
                $zips[$partIndex] ??= $this->openPart($name, $parts[$partIndex - 1] ?? '');

                if ($this->extract($zips[$partIndex], 'files/'.$path, $target, (string) $file['sha256'])) {
                    $result['restored']++;
                    $result['bytes'] += (int) $file['size'];
                } else {
                    $result['failed'][] = $path;
                }
            }
        } finally {
            foreach ($zips as $zip) {
                $zip->close();
            }
        }

        return $result;
    }

    /** @param list<string> $allowed */
    private function isSafePath(string $path, array $allowed): bool
    {
        if ($path === '' || str_contains($path, '..') || str_contains($path, '\\') || str_starts_with($path, '/') || str_contains($path, "\0") || preg_match('#^[A-Za-z]:#', $path) === 1) {
            return false;
        }

        foreach ($allowed as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function openPart(string $name, string $part): ZipArchive
    {
        $zip = new ZipArchive;
        if ($part === '' || $zip->open($this->catalog->partPath($name, $part)) !== true) {
            throw new RuntimeException('تکه‌ی پشتیبان باز نمی‌شود: '.$part);
        }

        return $zip;
    }

    /** یک فایل را با نام موقت می‌نویسد، هش را می‌سنجد و بعد جابه‌جا می‌کند */
    private function extract(ZipArchive $zip, string $entry, string $target, string $sha256): bool
    {
        $stream = $zip->getStream($entry);
        if (! is_resource($stream)) {
            return false;
        }

        $directory = dirname($target);
        is_dir($directory) || mkdir($directory, 0775, true);

        $temporary = $target.'.restoring-'.bin2hex(random_bytes(4));
        $handle = fopen($temporary, 'wb');
        if ($handle === false) {
            fclose($stream);

            return false;
        }

        $context = hash_init('sha256');
        while (! feof($stream)) {
            $chunk = fread($stream, 1024 * 1024);
            if ($chunk === false) {
                break;
            }
            hash_update($context, $chunk);
            fwrite($handle, $chunk);
        }
        fclose($stream);
        fclose($handle);

        if (hash_final($context) !== $sha256) {
            @unlink($temporary);

            return false;
        }

        // rename روی ویندوز اگر مقصد هست خطا می‌دهد؛ مقصد (نسخه‌ی قدیمی همان فایل) اول برداشته می‌شود
        if (is_file($target)) {
            @unlink($target);
        }

        return rename($temporary, $target);
    }

    /**
     * @param  array{restored: int, skipped_same: int, failed: list<string>, bytes: int}  $files
     * @param  array<string, mixed>  $expectedTables
     * @return array<string, mixed>
     */
    private function finish(string $name, string $type, float $started, array $files, array $expectedTables, string $root, bool $withFiles): array
    {
        $post = $this->tasks->run();
        $queued = $withFiles ? $this->tasks->queueMissingImageVersions($root.DIRECTORY_SEPARATOR.'public') : 0;

        $report = [
            'backup' => $name,
            'type' => $type,
            'restored_at' => now()->toIso8601String(),
            'duration_seconds' => round(microtime(true) - $started, 1),
            'files' => $files,
            'tables_mismatch' => $this->tableMismatches($expectedTables),
            'news' => $this->safeCount(fn (): int => News::query()->withTrashed()->count()),
            'media' => $this->safeCount(fn (): int => Media::query()->count()),
            'missing_news_images' => $withFiles ? $this->missingNewsImages($root.DIRECTORY_SEPARATOR.'public') : ['count' => 0, 'ids' => []],
            'regeneration_queued' => $queued,
            'post_tasks' => $post,
        ];

        Cache::put('ava:backup:last-restore', $report, now()->addDays(30));

        return $report;
    }

    /**
     * @param  array<string, mixed>  $expected
     * @return array<string, array{expected: int, actual: int}>
     */
    private function tableMismatches(array $expected): array
    {
        $mismatch = [];

        foreach ($expected as $table => $count) {
            $table = (string) $table;
            if (in_array($table, self::VOLATILE_TABLES, true) || ! Schema::hasTable($table)) {
                continue;
            }

            $actual = (int) DB::table($table)->count();
            if ($actual !== (int) $count) {
                $mismatch[$table] = ['expected' => (int) $count, 'actual' => $actual];
            }
        }

        return $mismatch;
    }

    /**
     * خبرهایی که تصویر شاخص دارند ولی فایل تصویرشان (هیچ‌کدام از نسخه‌ها) روی دیسک نیست.
     *
     * @return array{count: int, ids: list<int>}
     */
    private function missingNewsImages(string $publicRoot): array
    {
        $ids = [];
        $count = 0;

        try {
            News::query()->withTrashed()->whereNotNull('featured_media_id')->with('featuredMedia:id,path,sizes')->orderBy('id')->each(function (News $news) use ($publicRoot, &$ids, &$count): void {
                $media = $news->featuredMedia;
                if ($media === null) {
                    return;
                }

                $paths = [$media->path];
                foreach ((array) $media->sizes as $version) {
                    isset($version['path']) && $paths[] = (string) $version['path'];
                }

                foreach ($paths as $path) {
                    if (is_file($publicRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path))) {
                        return;
                    }
                }

                $count++;
                if (count($ids) < 50) {
                    $ids[] = (int) $news->getKey();
                }
            }, 200);
        } catch (Throwable $exception) {
            report($exception);
        }

        return ['count' => $count, 'ids' => $ids];
    }

    private function safeCount(Closure $callback): int
    {
        try {
            return $callback();
        } catch (Throwable) {
            return -1;
        }
    }
}
