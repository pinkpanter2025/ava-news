<?php

namespace App\Services\Backup;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\Ftp\FtpAdapter;
use RuntimeException;
use Throwable;

/**
 * کپی پشتیبان روی دیسک بیرونی (S3 یا FTP) با نگهداری جدا از نگهداری محلی.
 * روشن/خاموش، دیسک، مسیر و مدت نگهداری از تنظیم پنل (BackupSchedule) خوانده می‌شود و env فقط پیش‌فرض است.
 * خطای کپی بیرونی پشتیبان محلی را خراب نمی‌کند؛ فقط در لاگ سرور می‌ماند و false برمی‌گردد.
 */
class OffsiteCopier
{
    public function enabled(): bool
    {
        return (bool) app(BackupSchedule::class)->offsite()['enabled'];
    }

    /**
     * پکیج لازم هر دیسک نصب است؟ (هر دو پکیج عمداً در composer.json نیستند؛ فقط وقتی کپی بیرونی لازم شد نصب می‌شوند)
     *
     * @return array<string, bool> کلید = دیسک
     */
    public static function driversInstalled(): array
    {
        return ['s3' => class_exists(AwsS3V3Adapter::class), 'ftp' => class_exists(FtpAdapter::class)];
    }

    /** @return bool true اگر خاموش بود یا کپی کامل شد */
    public function copy(string $name): bool
    {
        if (! $this->enabled()) {
            return true;
        }

        $catalog = app(BackupCatalog::class);

        try {
            $settings = app(BackupSchedule::class)->offsite();
            $target = Storage::disk((string) $settings['disk']);
            $base = (string) $settings['path'];

            foreach ($catalog->filesOf($name) as $path) {
                $stream = Storage::disk(BackupCatalog::DISK)->readStream($path);
                if ($stream === null || ! $target->writeStream($base.'/'.basename($path), $stream)) {
                    throw new RuntimeException('copy failed: '.basename($path));
                }
                is_resource($stream) && fclose($stream);
            }

            $this->prune();

            return true;
        } catch (Throwable $exception) {
            report($exception);
            Log::warning('Offsite backup copy failed for '.$name);

            return false;
        }
    }

    /**
     * نگهداری روی دیسک بیرونی (جدا از محلی): از هر نوع (کامل/دیتابیس) طبق تعداد یا روز؛ جدیدترین همیشه می‌ماند.
     * نوع و زمان هر مجموعه از نام فایل (ava-news-{نوع}-Y-m-d-H-i-s) خوانده می‌شود؛ فایل‌های غیرپشتیبان دست نمی‌خورند.
     *
     * @return list<string> نام مجموعه‌های پاک‌شده (یا در dry-run: آنهایی که پاک می‌شدند)
     */
    public function prune(bool $dryRun = false): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $settings = app(BackupSchedule::class)->offsite();
        $target = Storage::disk((string) $settings['disk']);
        $base = (string) $settings['path'];

        /** @var array<string, array<string, list<string>>> $sets نوع ← نام مجموعه ← فایل‌ها */
        $sets = [];
        foreach ($target->files($base) as $path) {
            if (preg_match('/^(ava-news-(full|db)-\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-\d{2})\./', basename($path), $match) === 1) {
                $sets[$match[2]][$match[1]][] = $path;
            }
        }

        $deleted = [];
        foreach ($sets as $files) {
            // نام شامل تاریخ است؛ مرتب‌سازی معکوس = جدیدترین اول
            krsort($files);
            $names = array_keys($files);

            $excess = $settings['keep_mode'] === BackupSchedule::KEEP_DAYS
                ? array_values(array_filter(array_slice($names, 1), fn (string $name): bool => $this->createdAt($name)->lt(now()->subDays((int) $settings['keep_days']))))
                : array_slice($names, max(1, (int) $settings['keep_count']));

            foreach ($excess as $name) {
                $deleted[] = $name;
                $dryRun || $target->delete($files[$name]);
            }
        }

        return $deleted;
    }

    private function createdAt(string $name): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d-H-i-s', (string) preg_replace('/^ava-news-(?:full|db)-/', '', $name)) ?: CarbonImmutable::now();
    }
}
