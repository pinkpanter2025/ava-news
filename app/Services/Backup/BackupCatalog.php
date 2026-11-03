<?php

namespace App\Services\Backup;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/**
 * فهرست پشتیبان‌های ذخیره‌شده روی دیسک خصوصی `backups`.
 * نام فایل از مرورگر می‌آید؛ فقط نامی پذیرفته می‌شود که «واقعاً در همین فهرست» باشد،
 * پس مسیرنما (../) یا فایل دلخواه هرگز به دانلود یا بازگردانی نمی‌رسد.
 */
class BackupCatalog
{
    public const DISK = 'backups';

    /** پوشه‌ی پشتیبان‌های این برنامه (همان نام در config/backup.php) */
    public const DIRECTORY = 'ava-news';

    /**
     * جدیدترین اول.
     *
     * @return list<array{name: string, size: int, created_at: CarbonImmutable}>
     */
    public function all(): array
    {
        $disk = Storage::disk(self::DISK);
        $backups = [];

        foreach ($disk->files(self::DIRECTORY) as $path) {
            if (! str_ends_with(strtolower($path), '.zip')) {
                continue;
            }

            $backups[] = [
                'name' => basename($path),
                'size' => (int) $disk->size($path),
                'created_at' => CarbonImmutable::createFromTimestamp($disk->lastModified($path), (string) config('app.timezone')),
            ];
        }

        usort($backups, fn (array $a, array $b): int => [$b['created_at'], $b['name']] <=> [$a['created_at'], $a['name']]);

        return $backups;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_column($this->all(), 'name');
    }

    /** آیا این نام دقیقاً یکی از پشتیبان‌های موجود است؟ */
    public function exists(string $name): bool
    {
        return in_array($name, $this->names(), true);
    }

    /** مسیر کامل فایل روی سرور؛ فقط برای نام تأییدشده */
    public function absolutePath(string $name): string
    {
        return Storage::disk(self::DISK)->path(self::DIRECTORY.'/'.$name);
    }

    /** مسیر نسبی روی دیسک (برای دانلود) */
    public function diskPath(string $name): string
    {
        return self::DIRECTORY.'/'.$name;
    }
}
