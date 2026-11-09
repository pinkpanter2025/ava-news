<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\Cache;

/**
 * قفل موقت ورود پنل برای هر حساب و هر IP، پیش‌رونده.
 *
 * - بعد از N تلاش ناموفق (پیش‌فرض ۵) آن حساب یا آن IP به مدت M دقیقه (پیش‌فرض ۱۵) قفل می‌شود؛
 * - هر قفل بعدی در ۲۴ ساعت دو برابر قبلی است (۱۵، ۳۰، ۶۰، ... تا سقف ۲۴ ساعت) تا حمله‌ی آهسته هم بی‌اثر شود؛
 * - کلید حساب از شناسه‌ی واردشده ساخته می‌شود (نه وجود حساب)، پس قفل وجود یا نبود حساب را لو نمی‌دهد؛
 * - ورود موفق شمارنده‌ی آن حساب را صفر می‌کند؛ مدیر کل هم می‌تواند قفل یک حساب را بردارد.
 * در کش است (Redis روی سرور)، نه دیتابیس، تا حمله‌ی پرحجم دیتابیس را پر نکند.
 */
class LoginLockout
{
    private const PREFIX = 'ava:login-lock:';

    /** سقف قفل پیش‌رونده (دقیقه) */
    private const MAX_LOCK_MINUTES = 1440;

    public function __construct(private readonly AdminSecurity $security) {}

    /** ثانیه‌ی باقی‌مانده‌ی قفل (حساب یا IP، هر کدام بیشتر)؛ ۰ یعنی آزاد */
    public function secondsLeft(string $login, string $ip): int
    {
        $now = now()->getTimestamp();
        $until = max((int) Cache::get($this->key('until', 'account', $login), 0), (int) Cache::get($this->key('until', 'ip', $ip), 0));

        return max(0, $until - $now);
    }

    /**
     * ثبت یک تلاش ناموفق؛ اگر به حد رسید قفل می‌کند.
     *
     * @return bool آیا همین تلاش قفل ایجاد کرد
     */
    public function recordFailure(string $login, string $ip): bool
    {
        $locked = false;
        foreach (['account' => $login, 'ip' => $ip] as $type => $value) {
            $locked = $this->hit($type, $value) || $locked;
        }

        return $locked;
    }

    /** ورود موفق: شمارنده‌ی حساب صفر (سطح پیش‌رونده می‌ماند تا خودش تمام شود) */
    public function clearAccount(string $login): void
    {
        Cache::forget($this->key('fails', 'account', $login));
    }

    /** برداشتن قفل یک حساب توسط مدیر کل (شمارنده و سطح و زمان پایان) */
    public function unlockAccount(string $login): void
    {
        foreach (['fails', 'until', 'level'] as $part) {
            Cache::forget($this->key($part, 'account', $login));
        }
    }

    public function isAccountLocked(string $login): bool
    {
        return (int) Cache::get($this->key('until', 'account', $login), 0) > now()->getTimestamp();
    }

    private function hit(string $type, string $value): bool
    {
        $windowSeconds = $this->security->lockMinutes() * 60;
        $failsKey = $this->key('fails', $type, $value);
        $fails = (int) Cache::get($failsKey, 0) + 1;

        if ($fails < $this->security->maxAttempts()) {
            Cache::put($failsKey, $fails, $windowSeconds);

            return false;
        }

        // به حد رسید: قفل با مدت پیش‌رونده و شمارنده از نو
        $levelKey = $this->key('level', $type, $value);
        $level = (int) Cache::get($levelKey, 0);
        $minutes = min(self::MAX_LOCK_MINUTES, $this->security->lockMinutes() * (2 ** $level));
        Cache::put($this->key('until', $type, $value), now()->getTimestamp() + $minutes * 60, $minutes * 60);
        Cache::put($levelKey, $level + 1, 86400);
        Cache::forget($failsKey);

        return true;
    }

    private function key(string $part, string $type, string $value): string
    {
        return self::PREFIX.$part.':'.$type.':'.hash('sha256', mb_strtolower(trim($value)));
    }
}
