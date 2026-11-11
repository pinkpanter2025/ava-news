<?php

namespace App\Services\Backup;

use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * ساخت پشتیبان: dump کامل دیتابیس، و در نوع «کامل»، همه‌ی فایل‌های آپلودی (رسانه‌ها، لوگو، واترمارک، تبلیغ، فایل‌های ورودی).
 *
 * هر پشتیبان یک «فهرست» (manifest) دارد: مسیر، حجم و هش SHA-256 هر فایل و dump دیتابیس، به‌علاوه‌ی شمار ردیف‌های هر جدول.
 * فهرست داخل هر تکه‌ی zip هم هست تا یک فایل به‌تنهایی (روی سرور جدید) قابل بازگردانی باشد.
 * فایل meta آخر از همه نوشته می‌شود: پشتیبانِ نیمه‌کاره هرگز در فهرست پنل «کامل» دیده نمی‌شود.
 * پشتیبان بزرگ به تکه‌های حداکثر chunk_mb مگابایتی تقسیم می‌شود.
 */
class SiteBackupBuilder
{
    public const TYPE_FULL = 'full';

    public const TYPE_DB = 'db';

    /** پشتیبان ایمنی پیش از بازگردانی: همان «کامل»، فقط برای نگهداری جدا نشان‌گذاری می‌شود */
    public const TYPE_SAFETY = 'safety';

    /** تغییرات روزانه: دیتابیس کامل + فقط فایل‌های تازه یا تغییرکرده نسبت به آخرین «کامل» (با checksum) */
    public const TYPE_DIFF = 'diff';

    public const TYPES = [self::TYPE_FULL, self::TYPE_DB, self::TYPE_SAFETY, self::TYPE_DIFF];

    public const FORMAT = 1;

    /** ورودی dump دیتابیس داخل zip (همان الگوی DatabaseRestorer) */
    public const DUMP_ENTRY = 'db-dumps/database.sql';

    public function __construct(
        private readonly DatabaseDumper $dumper,
        private readonly BackupVerifier $verifier,
        private readonly OffsiteCopier $offsite,
        private readonly BackupCatalog $catalog,
    ) {}

    /**
     * @return string نام پشتیبان ساخته‌شده
     *
     * @throws RuntimeException
     */
    public function build(string $type = self::TYPE_FULL): string
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new RuntimeException('Unknown backup type.');
        }

        // تغییرات به یک «کامل» سالم پایه نیاز دارد؛ اگر نبود، همین الان یک کامل ساخته می‌شود (زنجیره از همان شروع می‌شود)
        $base = null;
        if ($type === self::TYPE_DIFF) {
            $base = $this->latestFull();
            if ($base === null) {
                return $this->build(self::TYPE_FULL);
            }
        }

        $name = 'ava-news-'.$type.'-'.now()->format('Y-m-d-H-i-s');
        $work = storage_path('app/backup-temp/'.$name);
        File::ensureDirectoryExists($work);

        try {
            $dumpPath = $work.DIRECTORY_SEPARATOR.'database.sql';
            $this->dumper->dump($dumpPath);

            $tables = $this->tableCounts();
            $files = $type === self::TYPE_DB ? [] : $this->collectFiles();
            $extra = [];

            // تغییرات: فقط فایل‌های تازه یا تغییرکرده نسبت به فهرست checksum «کامل» پایه؛ دیتابیس همیشه کامل و فشرده است
            if ($base !== null) {
                [$files, $extra] = $this->differential($files, $base);
            }

            $plan = $this->plan($files, (int) filesize($dumpPath));
            $manifest = $this->manifest($name, $type, $dumpPath, $tables, $plan) + $extra;
            $parts = $this->writeParts($name, $work, $dumpPath, $plan, $manifest);

            $this->store($name, $parts, $manifest, $work);
        } catch (Throwable $exception) {
            // پشتیبان ناقص روی دیسک نمی‌ماند (meta نوشته نشده، پس در فهرست هم نیامده؛ تکه‌های احتمالی پاک می‌شوند)
            $this->discardPartial($name);

            throw $exception instanceof RuntimeException ? $exception : new RuntimeException($exception->getMessage(), 0, $exception);
        } finally {
            File::deleteDirectory($work);
        }

        $this->verifier->verify($name);
        $this->offsite->copy($name);

        return $name;
    }

    /** جدیدترین «کامل» غیرخراب (پایه‌ی تغییرات) */
    private function latestFull(): ?string
    {
        foreach ($this->catalog->all() as $set) {
            if ($set['type'] === self::TYPE_FULL && ! $set['legacy'] && $set['health'] !== BackupCatalog::DAMAGED) {
                return $set['name'];
            }
        }

        return null;
    }

    /**
     * فایل‌های تازه یا تغییرکرده نسبت به «کامل» پایه (مقایسه‌ی sha256 و حجم).
     *
     * @param  list<array{abs: string, path: string, size: int}>  $files
     * @return array{0: list<array{abs: string, path: string, size: int}>, 1: array<string, mixed>}
     */
    private function differential(array $files, string $base): array
    {
        $baseManifest = $this->catalog->manifest($base) ?? [];
        $index = [];
        foreach ((array) ($baseManifest['files'] ?? []) as $entry) {
            $index[(string) $entry['path']] = ['size' => (int) $entry['size'], 'sha256' => (string) $entry['sha256']];
        }

        $changed = [];
        $seen = [];
        foreach ($files as $file) {
            $seen[$file['path']] = true;
            $known = $index[$file['path']] ?? null;

            if ($known === null || $known['size'] !== $file['size'] || $known['sha256'] !== hash_file('sha256', $file['abs'])) {
                $changed[] = $file;
            }
        }

        $deleted = array_values(array_diff(array_keys($index), array_keys($seen)));

        return [$changed, [
            'base' => $base,
            'base_files' => count($index),
            'total_files' => count($files),
            'unchanged_files' => count($files) - count($changed),
            // فایل‌هایی که بعد از کامل پایه پاک شده‌اند (فقط اطلاع؛ بازگردانی هرگز فایلی را پاک نمی‌کند)
            'deleted' => array_slice($deleted, 0, 5000),
        ]];
    }

    /**
     * @return list<array{abs: string, path: string, size: int}>
     */
    private function collectFiles(): array
    {
        $files = [];

        foreach ((array) config('ava-backup.sources') as $prefix => $directory) {
            if (! is_string($directory) || ! is_dir($directory)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->isLink() || $file->getFilename() === '.gitignore') {
                    continue;
                }

                $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen(rtrim($directory, '/\\')) + 1));
                $files[] = ['abs' => $file->getPathname(), 'path' => $prefix.'/'.$relative, 'size' => (int) $file->getSize()];
            }
        }

        usort($files, fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return $files;
    }

    /**
     * تقسیم فایل‌ها به تکه‌ها؛ dump دیتابیس در تکه‌ی اول است.
     *
     * @param  list<array{abs: string, path: string, size: int}>  $files
     * @return list<array{files: list<array{abs: string, path: string, size: int, sha256: string}>, bytes: int}>
     */
    private function plan(array $files, int $dumpBytes): array
    {
        $limit = (int) max(1024, (float) config('ava-backup.chunk_mb') * 1024 * 1024);
        $parts = [];
        $current = [];
        $bytes = $dumpBytes;

        foreach ($files as $file) {
            if ($current !== [] && $bytes + $file['size'] > $limit) {
                $parts[] = ['files' => $current, 'bytes' => $bytes];
                $current = [];
                $bytes = 0;
            }

            $current[] = $file + ['sha256' => (string) hash_file('sha256', $file['abs'])];
            $bytes += $file['size'];
        }

        // تکه‌ی اول (حاوی dump) همیشه هست، حتی برای پشتیبان فقط دیتابیس
        $parts[] = ['files' => $current, 'bytes' => $bytes];

        return $parts;
    }

    /**
     * @param  list<array{files: list<array{abs: string, path: string, size: int, sha256: string}>, bytes: int}>  $plan
     * @param  array<string, int>  $tables
     * @return array<string, mixed>
     */
    private function manifest(string $name, string $type, string $dumpPath, array $tables, array $plan): array
    {
        $partNames = $this->partNames($name, count($plan));
        $entries = [];
        $fileCount = 0;
        $fileBytes = 0;

        foreach ($plan as $index => $part) {
            foreach ($part['files'] as $file) {
                $entries[] = ['path' => $file['path'], 'size' => $file['size'], 'sha256' => $file['sha256'], 'part' => $index + 1];
                $fileCount++;
                $fileBytes += $file['size'];
            }
        }

        return [
            'format' => self::FORMAT,
            'app' => 'ava-news',
            'name' => $name,
            'type' => $type,
            'created_at' => now()->toIso8601String(),
            'database' => [
                'name' => (string) config('database.connections.'.config('database.default').'.database'),
                'entry' => self::DUMP_ENTRY,
                'size' => (int) filesize($dumpPath),
                'sha256' => (string) hash_file('sha256', $dumpPath),
                'tables' => $tables,
            ],
            'counts' => ['news' => $tables['news'] ?? 0, 'media' => $tables['media'] ?? 0, 'files' => $fileCount, 'file_bytes' => $fileBytes, 'tables' => count($tables)],
            'parts' => $partNames,
            'files' => $entries,
        ];
    }

    /** @return list<string> */
    private function partNames(string $name, int $count): array
    {
        if ($count === 1) {
            return [$name.'.zip'];
        }

        return array_map(fn (int $i): string => sprintf('%s.part%02d.zip', $name, $i), range(1, $count));
    }

    /**
     * @param  list<array{files: list<array{abs: string, path: string, size: int, sha256: string}>, bytes: int}>  $plan
     * @param  array<string, mixed>  $manifest
     * @return list<string> مسیر تکه‌های ساخته‌شده در پوشه‌ی کار
     *
     * @throws RuntimeException
     */
    private function writeParts(string $name, string $work, string $dumpPath, array $plan, array $manifest): array
    {
        $json = (string) json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $paths = [];

        foreach ($manifest['parts'] as $index => $partName) {
            $path = $work.DIRECTORY_SEPARATOR.$partName;
            $zip = new ZipArchive;

            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Cannot create backup archive.');
            }

            $zip->addFromString('manifest.json', $json);

            if ($index === 0) {
                $zip->addFile($dumpPath, self::DUMP_ENTRY);
                $zip->setCompressionName(self::DUMP_ENTRY, ZipArchive::CM_DEFLATE);
            }

            foreach ($plan[$index]['files'] as $file) {
                $entry = 'files/'.$file['path'];
                $zip->addFile($file['abs'], $entry);
                // تصویر WebP، ویدیو و پادکست از قبل فشرده‌اند؛ فشرده‌سازی دوباره فقط وقت می‌گیرد
                $zip->setCompressionName($entry, ZipArchive::CM_STORE);
            }

            if (! $zip->close()) {
                throw new RuntimeException('Cannot write backup archive.');
            }

            $paths[] = $path;
        }

        return $paths;
    }

    /**
     * تکه‌ها و فایل‌های جانبی را روی دیسک `backups` می‌گذارد؛ meta (علامت کامل بودن) آخر از همه.
     *
     * @param  list<string>  $parts
     * @param  array<string, mixed>  $manifest
     */
    private function store(string $name, array $parts, array $manifest, string $work): void
    {
        $disk = Storage::disk(BackupCatalog::DISK);
        $directory = BackupCatalog::DIRECTORY;

        foreach ($parts as $path) {
            $stream = fopen($path, 'rb');
            if ($stream === false || ! $disk->writeStream($directory.'/'.basename($path), $stream)) {
                throw new RuntimeException('Cannot store backup archive.');
            }
            is_resource($stream) && fclose($stream);
        }

        $disk->put($directory.'/'.$name.'.manifest.json', (string) json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $disk->put($directory.'/'.$name.'.meta.json', (string) json_encode([
            'format' => self::FORMAT,
            'name' => $name,
            'type' => $manifest['type'],
            'created_at' => $manifest['created_at'],
            'parts' => $manifest['parts'],
            'counts' => $manifest['counts'],
            'database' => ['name' => $manifest['database']['name'], 'size' => $manifest['database']['size']],
        ] + (isset($manifest['base']) ? ['base' => $manifest['base']] : []), JSON_UNESCAPED_UNICODE));
    }

    private function discardPartial(string $name): void
    {
        $disk = Storage::disk(BackupCatalog::DISK);

        foreach ($disk->files(BackupCatalog::DIRECTORY) as $path) {
            if (str_starts_with(basename($path), $name.'.')) {
                $disk->delete($path);
            }
        }
    }

    /** @return array<string, int> */
    private function tableCounts(): array
    {
        $counts = [];

        foreach (Schema::getTableListing() as $table) {
            $table = (string) preg_replace('/^[^.]+\./', '', (string) $table);
            $counts[$table] = (int) DB::table($table)->count();
        }

        ksort($counts);

        return $counts;
    }
}
