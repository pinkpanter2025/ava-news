<?php

namespace App\Enums;

/**
 * وضعیت سلامت یک سرویس در داشبورد.
 * برچسب متنی کنار رنگ می‌آید تا وضعیت فقط به رنگ وابسته نباشد (دسترس‌پذیری).
 */
enum ServiceHealth: string
{
    case Healthy = 'healthy';
    case Warning = 'warning';
    case Error = 'error';

    /** برچسب فارسی وضعیت */
    public function label(): string
    {
        return match ($this) {
            self::Healthy => 'سالم',
            self::Warning => 'هشدار',
            self::Error => 'خطا',
        };
    }

    /** نام رنگ Filament */
    public function color(): string
    {
        return match ($this) {
            self::Healthy => 'success',
            self::Warning => 'warning',
            self::Error => 'danger',
        };
    }

    /** بدترین وضعیت از بین چند وضعیت (برای خلاصه کلی) */
    public static function worst(self ...$healths): self
    {
        if (in_array(self::Error, $healths, true)) {
            return self::Error;
        }

        return in_array(self::Warning, $healths, true) ? self::Warning : self::Healthy;
    }
}
