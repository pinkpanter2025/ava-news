<?php

namespace App\Services\System;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * گزارش فقط‌خواندنی حجم پوشه‌های رسانه، پشتیبان و لاگ و حجم دیتابیس.
 * هیچ فایلی پاک یا تغییر نمی‌کند. شمارش پوشه‌ها سنگین است، پس چند دقیقه کش می‌شود.
 */
class StorageReport
{
    private const CACHE_SECONDS = 300;

    /** @return array<string, string> کلید ← مسیر پوشه */
    public function folders(): array
    {
        return [
            'media' => storage_path('app/public'),
            'backups' => storage_path('app/backups'),
            'logs' => storage_path('logs'),
        ];
    }

    /**
     * @return array{media: int, backups: int, logs: int, database: int|null}
     */
    public function sizes(): array
    {
        /** @var array{media: int, backups: int, logs: int, database: int|null} */
        return Cache::remember('ava:storage-report', self::CACHE_SECONDS, fn (): array => [
            'media' => $this->directorySize($this->folders()['media']),
            'backups' => $this->directorySize($this->folders()['backups']),
            'logs' => $this->directorySize($this->folders()['logs']),
            'database' => $this->databaseSize(),
        ]);
    }

    /** بعد از عملیات نگهداری، عددها دوباره حساب شوند */
    public function refresh(): void
    {
        Cache::forget('ava:storage-report');
    }

    /** مجموع حجم فایل‌های یک پوشه (بایت)؛ پوشه‌ی ناموجود صفر است */
    public function directorySize(string $path): int
    {
        if (! is_dir($path)) {
            return 0;
        }

        $total = 0;

        try {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if ($file->isFile() && ! $file->isLink()) {
                    $total += (int) $file->getSize();
                }
            }
        } catch (Throwable) {
            // پوشه‌ای که خوانده نشود، فقط از جمع کم می‌شود؛ گزارش نباید صفحه را خراب کند
        }

        return $total;
    }

    /** حجم داده و ایندکس دیتابیس فعلی (بایت)؛ اگر خوانده نشد null */
    public function databaseSize(): ?int
    {
        try {
            $size = DB::table('information_schema.tables')
                ->where('table_schema', DB::connection()->getDatabaseName())
                ->selectRaw('COALESCE(SUM(data_length + index_length), 0) as bytes')
                ->value('bytes');

            return (int) $size;
        } catch (Throwable) {
            return null;
        }
    }

    /** نمایش خوانا: 1.5 مگابایت */
    public static function humanSize(?int $bytes): string
    {
        if ($bytes === null) {
            return 'نامشخص';
        }

        $units = ['بایت', 'کیلوبایت', 'مگابایت', 'گیگابایت', 'ترابایت'];
        $value = (float) $bytes;
        $index = 0;

        while ($value >= 1024 && $index < count($units) - 1) {
            $value /= 1024;
            $index++;
        }

        return ($index === 0 ? (string) (int) $value : number_format($value, 1)).' '.$units[$index];
    }
}
