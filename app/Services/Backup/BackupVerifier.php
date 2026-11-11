<?php

namespace App\Services\Backup;

use Throwable;
use ZipArchive;

/**
 * بررسی سلامت یک پشتیبان: همه‌ی تکه‌ها باز می‌شوند، فهرست داخل zip با فهرست کنار آن یکی است،
 * dump دیتابیس و هر فایل فهرست در zip هست و حجم و هش SHA-256 آن با فهرست می‌خواند.
 * نتیجه («سالم» یا «خراب» و فهرست مشکل‌ها) کنار پشتیبان ذخیره و در پنل نمایش داده می‌شود.
 */
class BackupVerifier
{
    public function __construct(private readonly BackupCatalog $catalog) {}

    /**
     * @param  bool  $deep  هش همه‌ی فایل‌ها خوانده شود (کند ولی کامل)؛ false فقط وجود و حجم را می‌سنجد
     * @return array{status: string, problems: list<string>, files: int}
     */
    public function verify(string $name, bool $deep = true): array
    {
        $set = $this->catalog->find($name);
        if ($set === null) {
            return ['status' => BackupCatalog::DAMAGED, 'problems' => ['پشتیبان پیدا نشد.'], 'files' => 0];
        }

        $result = $set['legacy'] ? $this->verifyLegacy($name) : $this->verifySet($name, $set['parts'], $deep);

        if (! $set['legacy']) {
            $this->catalog->writeHealth($name, $result['status'], $result['problems']);
        }

        return $result;
    }

    /** @return array{status: string, problems: list<string>, files: int} */
    private function verifyLegacy(string $name): array
    {
        $zip = new ZipArchive;
        if ($zip->open($this->catalog->absolutePath($name)) !== true) {
            return ['status' => BackupCatalog::DAMAGED, 'problems' => ['فایل zip باز نمی‌شود.'], 'files' => 0];
        }

        $hasDump = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (preg_match('#^db-dumps[/\\\\][^/\\\\]+\.sql$#', (string) $zip->getNameIndex($i)) === 1) {
                $hasDump = true;
            }
        }
        $zip->close();

        // پشتیبان قدیمی فهرست ندارد؛ فقط می‌شود دید باز می‌شود و dump دارد
        return $hasDump
            ? ['status' => BackupCatalog::UNCHECKED, 'problems' => ['پشتیبان قدیمی بدون فهرست است (فقط بازگردانی دیتابیس)؛ سلامت فایل‌ها قابل سنجش نیست.'], 'files' => 0]
            : ['status' => BackupCatalog::DAMAGED, 'problems' => ['dump دیتابیس داخل پشتیبان نیست.'], 'files' => 0];
    }

    /**
     * @param  list<string>  $parts
     * @return array{status: string, problems: list<string>, files: int}
     */
    private function verifySet(string $name, array $parts, bool $deep): array
    {
        $problems = [];
        $manifest = $this->catalog->manifest($name);

        if ($manifest === null) {
            return ['status' => BackupCatalog::DAMAGED, 'problems' => ['فهرست پشتیبان (manifest) پیدا نشد.'], 'files' => 0];
        }

        $expected = (string) json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        /** @var array<int, ZipArchive> $zips */
        $zips = [];

        foreach ($parts as $index => $part) {
            $zip = new ZipArchive;
            if ($zip->open($this->catalog->partPath($name, $part)) !== true) {
                $problems[] = 'تکه‌ی «'.$part.'» باز نمی‌شود.';

                continue;
            }

            if ($zip->getFromName('manifest.json') !== $expected) {
                $problems[] = 'فهرست داخل «'.$part.'» با فهرست پشتیبان یکی نیست.';
            }

            $zips[$index + 1] = $zip;
        }

        $problems = array_merge($problems, $this->verifyDump($manifest, $zips[1] ?? null, $deep));

        // تغییرات به کامل پایه‌اش وابسته است: پایه باید باشد و خودش سالم (checksum همه‌ی فایل‌هایش) باشد
        $baseName = (string) ($manifest['base'] ?? '');
        if ($baseName !== '') {
            $base = $this->catalog->find($baseName);
            if ($base === null) {
                $problems[] = 'پشتیبان کامل پایه («'.$baseName.'») پیدا نشد؛ این تغییرات بدون آن قابل بازگردانی نیست.';
            } elseif ($this->verify($baseName, $deep)['status'] !== BackupCatalog::HEALTHY) {
                $problems[] = 'پشتیبان کامل پایه («'.$baseName.'») خراب است.';
            }
        }

        $checked = 0;
        foreach ((array) ($manifest['files'] ?? []) as $file) {
            $checked++;
            $problem = $this->verifyFile((array) $file, $zips[(int) ($file['part'] ?? 1)] ?? null, $deep);
            if ($problem !== null) {
                $problems[] = $problem;
                if (count($problems) >= 50) {
                    break;
                }
            }
        }

        foreach ($zips as $zip) {
            $zip->close();
        }

        return ['status' => $problems === [] ? BackupCatalog::HEALTHY : BackupCatalog::DAMAGED, 'problems' => $problems, 'files' => $checked];
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return list<string>
     */
    private function verifyDump(array $manifest, ?ZipArchive $zip, bool $deep): array
    {
        $database = (array) ($manifest['database'] ?? []);
        $entry = (string) ($database['entry'] ?? SiteBackupBuilder::DUMP_ENTRY);

        if ($zip === null) {
            return ['dump دیتابیس بررسی نشد (تکه‌ی اول باز نمی‌شود).'];
        }

        $stat = $zip->statName($entry);
        if ($stat === false) {
            return ['dump دیتابیس داخل پشتیبان نیست.'];
        }
        if ((int) $stat['size'] !== (int) ($database['size'] ?? -1) || (int) $stat['size'] === 0) {
            return ['حجم dump دیتابیس با فهرست نمی‌خواند.'];
        }
        if ($deep && $this->hash($zip, $entry) !== ($database['sha256'] ?? null)) {
            return ['هش dump دیتابیس با فهرست نمی‌خواند (فایل خراب است).'];
        }

        return [];
    }

    /** @param array<string, mixed> $file */
    private function verifyFile(array $file, ?ZipArchive $zip, bool $deep): ?string
    {
        $path = (string) ($file['path'] ?? '');
        if ($zip === null) {
            return 'فایل «'.$path.'» بررسی نشد (تکه‌اش باز نمی‌شود).';
        }

        $entry = 'files/'.$path;
        $stat = $zip->statName($entry);
        if ($stat === false) {
            return 'فایل «'.$path.'» داخل پشتیبان نیست.';
        }
        if ((int) $stat['size'] !== (int) ($file['size'] ?? -1)) {
            return 'حجم فایل «'.$path.'» با فهرست نمی‌خواند.';
        }
        if ($deep && $this->hash($zip, $entry) !== ($file['sha256'] ?? null)) {
            return 'هش فایل «'.$path.'» با فهرست نمی‌خواند (خراب است).';
        }

        return null;
    }

    private function hash(ZipArchive $zip, string $entry): ?string
    {
        try {
            $stream = $zip->getStream($entry);
        } catch (Throwable) {
            return null;
        }

        if (! is_resource($stream)) {
            return null;
        }

        $context = hash_init('sha256');
        while (! feof($stream)) {
            $chunk = fread($stream, 1024 * 1024);
            if ($chunk === false) {
                fclose($stream);

                return null;
            }
            hash_update($context, $chunk);
        }
        fclose($stream);

        return hash_final($context);
    }
}
