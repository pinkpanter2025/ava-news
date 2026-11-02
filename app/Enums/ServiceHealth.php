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

    /** سرویسی که هنوز راه‌اندازی نشده؛ خرابی نیست و نباید قرمز دیده شود */
    case NotConfigured = 'not_configured';

    /** برچسب فارسی وضعیت */
    public function label(): string
    {
        return match ($this) {
            self::Healthy => 'سالم',
            self::Warning => 'هشدار',
            self::Error => 'خطا',
            self::NotConfigured => 'تنظیم نشده',
        };
    }

    /** برچسب «وضعیت کلی»؛ اگر هیچ سرویسی راه‌اندازی نشده باشد پیام جدا دارد */
    public function overallLabel(): string
    {
        return $this === self::NotConfigured ? 'هنوز راه‌اندازی نشده' : $this->label();
    }

    /** نام رنگ Filament */
    public function color(): string
    {
        return match ($this) {
            self::Healthy => 'success',
            self::Warning => 'warning',
            self::Error => 'danger',
            self::NotConfigured => 'gray',
        };
    }

    /**
     * بدترین وضعیت از بین چند وضعیت (برای خلاصه کلی).
     * سرویس‌های تنظیم‌نشده شمرده نمی‌شوند؛ فقط اگر همه تنظیم‌نشده باشند نتیجه «تنظیم نشده» است.
     */
    public static function worst(self ...$healths): self
    {
        $configured = array_filter($healths, fn (self $health): bool => $health !== self::NotConfigured);

        if ($configured === []) {
            return self::NotConfigured;
        }

        if (in_array(self::Error, $configured, true)) {
            return self::Error;
        }

        return in_array(self::Warning, $configured, true) ? self::Warning : self::Healthy;
    }
}
