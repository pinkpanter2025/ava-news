<?php

namespace App\Services\Auth;

use App\Services\SettingService;

/**
 * تنظیمات امنیت ورود پنل (از «تنظیمات سایت ← امنیت ورود»، با پیش‌فرض‌های امن).
 * مقدار بیرون از بازه‌ی مجاز به نزدیک‌ترین حد برمی‌گردد تا تنظیم اشتباه پنل را قفل یا بی‌دفاع نکند.
 */
class AdminSecurity
{
    public const IDLE_KEY = 'admin_idle_minutes';

    public const ATTEMPTS_KEY = 'login_max_attempts';

    public const LOCK_KEY = 'login_lock_minutes';

    public const DEFAULT_IDLE_MINUTES = 60;

    public const DEFAULT_MAX_ATTEMPTS = 5;

    public const DEFAULT_LOCK_MINUTES = 15;

    /** بازه‌های مجاز [کمینه، بیشینه] */
    public const IDLE_RANGE = [10, 480];

    public const ATTEMPTS_RANGE = [3, 20];

    public const LOCK_RANGE = [5, 1440];

    /** هشدار خروج این مدت پیش از پایان نشان داده می‌شود (ثانیه) */
    public const WARNING_SECONDS = 120;

    /** فاصله‌ی درخواست سبک «زنده نگه داشتن» وقتی کاربر فعال است (ثانیه)؛ حداکثر ۵ دقیقه */
    public const KEEPALIVE_SECONDS = 300;

    public function __construct(private readonly SettingService $settings) {}

    public function idleMinutes(): int
    {
        return $this->bounded(self::IDLE_KEY, self::DEFAULT_IDLE_MINUTES, self::IDLE_RANGE);
    }

    public function maxAttempts(): int
    {
        return $this->bounded(self::ATTEMPTS_KEY, self::DEFAULT_MAX_ATTEMPTS, self::ATTEMPTS_RANGE);
    }

    public function lockMinutes(): int
    {
        return $this->bounded(self::LOCK_KEY, self::DEFAULT_LOCK_MINUTES, self::LOCK_RANGE);
    }

    /** @param  array{0: int, 1: int}  $range */
    private function bounded(string $key, int $default, array $range): int
    {
        $value = $this->settings->get($key, $default);
        $value = is_numeric($value) ? (int) $value : $default;

        return max($range[0], min($range[1], $value));
    }
}
