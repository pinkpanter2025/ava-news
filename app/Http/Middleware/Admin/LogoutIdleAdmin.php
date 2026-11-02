<?php

namespace App\Http\Middleware\Admin;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * خروج خودکار پنل بعد از بی‌فعالیتی (پیش‌فرض ۳۰ دقیقه، config/admin.php).
 *
 * چرا middleware جدا و نه کم کردن SESSION_LIFETIME: عمر session سایت عمومی (۱۲۰ دقیقه) نباید
 * به‌خاطر پنل کوتاه شود. زمان آخرین فعالیت پنل در session نگه داشته می‌شود و فقط درخواست‌های پنل
 * (شامل درخواست‌های Livewire، چون این middleware پایدار ثبت شده) آن را تمدید می‌کنند.
 */
class LogoutIdleAdmin
{
    public const SESSION_KEY = 'admin.last_activity_at';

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
            throw new AuthenticationException(
                'Session expired due to inactivity.',
                [Filament::getAuthGuard()],
                Filament::getLoginUrl(),
            );
        }

        self::markActive();

        return $next($request);
    }

    /** ثبت «همین حالا» به‌عنوان آخرین فعالیت پنل (بعد از هر درخواست پنل و هر ورود تازه) */
    public static function markActive(): void
    {
        session()->put(self::SESSION_KEY, now()->getTimestamp());
    }

    private function isExpired(int $lastActivityAt): bool
    {
        $timeoutSeconds = (int) config('admin.idle_timeout_minutes', 30) * 60;

        return now()->getTimestamp() - $lastActivityAt > $timeoutSeconds;
    }
}
