<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * کپی پشتیبان روی دیسک بیرونی (S3، FTP و …) برای فاز ۹. با env خاموش/روشن می‌شود (BACKUP_OFFSITE_ENABLED).
 * خطای کپی بیرونی پشتیبان محلی را خراب نمی‌کند؛ فقط در لاگ سرور می‌ماند و false برمی‌گردد.
 */
class OffsiteCopier
{
    public function enabled(): bool
    {
        return (bool) config('ava-backup.offsite.enabled');
    }

    /** @return bool true اگر خاموش بود یا کپی کامل شد */
    public function copy(string $name): bool
    {
        if (! $this->enabled()) {
            return true;
        }

        $catalog = app(BackupCatalog::class);

        try {
            $target = Storage::disk((string) config('ava-backup.offsite.disk'));
            $base = trim((string) config('ava-backup.offsite.path'), '/');

            foreach ($catalog->filesOf($name) as $path) {
                $stream = Storage::disk(BackupCatalog::DISK)->readStream($path);
                if ($stream === null || ! $target->writeStream($base.'/'.basename($path), $stream)) {
                    throw new RuntimeException('copy failed: '.basename($path));
                }
                is_resource($stream) && fclose($stream);
            }

            return true;
        } catch (Throwable $exception) {
            report($exception);
            Log::warning('Offsite backup copy failed for '.$name);

            return false;
        }
    }
}
