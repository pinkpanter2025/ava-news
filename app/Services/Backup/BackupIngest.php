<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * ثبت یک فایل پشتیبان بیرونی (مثلاً کپی‌شده روی سرور جدید) در فهرست پشتیبان‌ها.
 * مسیر می‌تواند خود zip (یا یکی از تکه‌هایش) باشد؛ فهرست از داخل zip خوانده می‌شود و تکه‌های هم‌نام کنار آن پیدا می‌شوند.
 * هیچ فایلی از مقصد پاک نمی‌شود و اگر همان نام قبلاً ثبت شده باشد دوباره ثبت نمی‌شود.
 */
class BackupIngest
{
    public function __construct(private readonly BackupCatalog $catalog) {}

    /**
     * @return string نام پشتیبان در فهرست
     *
     * @throws RuntimeException
     */
    public function register(string $path): string
    {
        $real = realpath($path);
        if ($real === false || ! is_file($real) || ! str_ends_with(strtolower($real), '.zip')) {
            throw new RuntimeException('فایل پشتیبان (zip) پیدا نشد.');
        }

        $manifest = $this->manifestOf($real);
        $name = (string) ($manifest['name'] ?? '');
        if ($manifest === null || preg_match('/^ava-news-(full|db|safety)-[0-9-]+$/', $name) !== 1) {
            throw new RuntimeException('این zip فهرست (manifest) پشتیبان ندارد؛ پشتیبان قدیمی را از راه پنل بازگردانید.');
        }

        if ($this->catalog->exists($name)) {
            return $name;
        }

        $disk = Storage::disk(BackupCatalog::DISK);
        $directory = BackupCatalog::DIRECTORY;
        $source = dirname($real);

        foreach ((array) $manifest['parts'] as $part) {
            $file = $source.DIRECTORY_SEPARATOR.$part;
            if (! is_file($file)) {
                throw new RuntimeException('تکه‌ی پشتیبان کنار فایل نیست: '.$part);
            }

            $stream = fopen($file, 'rb');
            if ($stream === false || ! $disk->writeStream($directory.'/'.$part, $stream)) {
                throw new RuntimeException('کپی تکه‌ی پشتیبان ممکن نشد: '.$part);
            }
            is_resource($stream) && fclose($stream);
        }

        $disk->put($directory.'/'.$name.'.manifest.json', (string) json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $disk->put($directory.'/'.$name.'.meta.json', (string) json_encode([
            'format' => $manifest['format'] ?? 1,
            'name' => $name,
            'type' => $manifest['type'],
            'created_at' => $manifest['created_at'],
            'parts' => $manifest['parts'],
            'counts' => $manifest['counts'] ?? [],
            'database' => ['name' => $manifest['database']['name'] ?? '', 'size' => $manifest['database']['size'] ?? 0],
        ], JSON_UNESCAPED_UNICODE));

        return $name;
    }

    /** @return array<string, mixed>|null */
    private function manifestOf(string $zipPath): ?array
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            return null;
        }

        $json = $zip->getFromName('manifest.json');
        $zip->close();

        $decoded = is_string($json) ? json_decode($json, true) : null;

        return is_array($decoded) ? $decoded : null;
    }
}
