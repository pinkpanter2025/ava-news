<?php

namespace App\Http\Middleware\Admin;

use App\Services\Auth\AdminSecurity;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * خروج خودکار پنل فقط بعد از بی‌کاری واقعی (پیش‌فرض ۶۰ دقیقه، «تنظیمات سایت ← امنیت ورود»).
 *
 * «فعالیت» سمت سرور یعنی: بارگذاری صفحه، درخواست Livewire که کاربر زده (کلیک، تایپ، ذخیره)، و درخواست سبک
 * keepalive که اسکریپت پنل فقط وقتی کاربر در صفحه فعالیت داشته (تایپ، کلیک، حرکت موس، اسکرول) می‌فرستد.
 * درخواست‌های پس‌زمینه‌ی خودکار (wire:poll مثل شمارنده‌ی اعلان‌ها) فعالیت حساب نمی‌شوند؛ وگرنه پنلِ باز و رهاشده
 * هرگز خارج نمی‌شد.
 *
 * چرا middleware جدا و نه کم کردن SESSION_LIFETIME: عمر session سایت عمومی نباید به‌خاطر پنل کوتاه شود.
 */
class LogoutIdleAdmin
{
    public const SESSION_KEY = 'admin.last_activity_at';

    public function __construct(private readonly AdminSecurity $security) {}

    /**
     * @throws AuthenticationException
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! Filament::auth()->check()) {
            return $next($request);
        }

        $session = $request->session();
        $lastActivityAt = $session->get(self::SESSION_KEY);

        if (is_int($lastActivityAt) && $this->isExpired($lastActivityAt)) {
            Filament::auth()->logout();
            $session->invalidate();
            $session->regenerateToken();

            // درخواست عادی به صفحه ورود هدایت می‌شود و درخواست Livewire/JSON پاسخ ۴۰۱ می‌گیرد
            // (اسکریپت پنل ۴۰۱ را می‌گیرد و پنجره‌ی ورود دوباره را باز می‌کند تا فرم از دست نرود)
            throw new AuthenticationException(
                'Session expired due to inactivity.',
                [Filament::getAuthGuard()],
                Filament::getLoginUrl(),
            );
        }

        if (! is_int($lastActivityAt) || ! self::isBackgroundRequest($request)) {
            self::markActive();
        }

        return $next($request);
    }

    /** ثبت «همین حالا» به‌عنوان آخرین فعالیت پنل (بعد از هر فعالیت واقعی، keepalive و هر ورود تازه) */
    public static function markActive(): void
    {
        session()->put(self::SESSION_KEY, now()->getTimestamp());
    }

    /** ثانیه‌ی باقی‌مانده تا خروج بر اساس آخرین فعالیت ثبت‌شده */
    public static function secondsLeft(int $idleMinutes): int
    {
        $last = session(self::SESSION_KEY);

        return is_int($last) ? max(0, $last + $idleMinutes * 60 - now()->getTimestamp()) : $idleMinutes * 60;
    }

    /**
     * درخواست Livewire که فقط «تازه‌سازی» خودکار است (wire:poll): هیچ تغییری در داده ندارد و تنها فراخوانی‌اش $refresh است.
     */
    public static function isBackgroundRequest(Request $request): bool
    {
        if (! $request->hasHeader('X-Livewire')) {
            return false;
        }

        $components = $request->input('components');
        if (! is_array($components) || $components === []) {
            return false;
        }

        foreach ($components as $component) {
            $updates = $component['updates'] ?? [];
            $calls = $component['calls'] ?? [];
            if ($updates !== [] || ! is_array($calls) || $calls === []) {
                return false;
            }
            foreach ($calls as $call) {
                if (($call['method'] ?? null) !== '$refresh') {
                    return false;
                }
            }
        }

        return true;
    }

    private function isExpired(int $lastActivityAt): bool
    {
        return now()->getTimestamp() - $lastActivityAt > $this->security->idleMinutes() * 60;
    }
}
