<?php

namespace App\Services\Auth;

use App\Models\User;

/**
 * باطل کردن نشست‌های پنل یک کاربر با «شماره‌ی نشست» (users.session_epoch).
 *
 * هر نشست پنل هنگام ورود شماره‌ی فعلی کاربر را نگه می‌دارد؛ با تغییر رمز، «باطل کردن نشست‌ها» یا قفل حساب
 * شماره زیاد می‌شود و میان‌افزار EnforceSessionEpoch هر نشست با شماره‌ی کهنه‌تر را خارج می‌کند.
 * چرا این روش: مستقل از درایور نشست (database، redis، file) کار می‌کند و نیازی به پیدا و پاک کردن ردیف نشست‌ها ندارد.
 */
class AdminSessions
{
    public const SESSION_KEY = 'admin.session_epoch';

    /** نشست جاری را با شماره‌ی فعلی کاربر هم‌گام می‌کند (بعد از ورود، یا تغییر رمز خود کاربر) */
    public function remember(User $user): void
    {
        session()->put(self::SESSION_KEY, (int) $user->session_epoch);
    }

    /** آیا نشست جاری کهنه است؟ نشست‌های پیش از این قابلیت (بدون شماره) یک بار هم‌گام می‌شوند */
    public function isStale(User $user): bool
    {
        $stored = session(self::SESSION_KEY);
        if (! is_int($stored)) {
            $this->remember($user);

            return false;
        }

        return $stored < (int) $user->session_epoch;
    }

    /**
     * همه‌ی نشست‌های کاربر را باطل می‌کند.
     *
     * @param  bool  $keepCurrent  نشست همین درخواست (مثلاً کاربری که رمز خودش را عوض کرده) بماند
     */
    public function revoke(User $user, bool $keepCurrent = false): void
    {
        User::query()->whereKey($user->getKey())->increment('session_epoch');
        $user->session_epoch = (int) User::query()->whereKey($user->getKey())->value('session_epoch');

        if ($keepCurrent) {
            $this->remember($user);
        }
    }
}
