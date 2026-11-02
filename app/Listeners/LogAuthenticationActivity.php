<?php

namespace App\Listeners;

use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * ثبت ورودهای موفق و ناموفق در لاگ فعالیت (نام لاگ: auth) برای ردیابی حمله و ممیزی امنیتی.
 * از رویدادهای خود لاراول استفاده می‌کنیم تا ورود پنل (Filament) و سایت عمومی (Fortify) هر دو پوشش داده شوند.
 * این کلاس با کشف خودکار listenerهای لاراول ثبت می‌شود (متدهای handle*).
 */
class LogAuthenticationActivity
{
    public const LOG_NAME = 'auth';

    /** حداکثر طول متن ورودی کاربر در لاگ، تا ورودی‌های بسیار بلند جدول را پر نکنند */
    private const MAX_INPUT_LENGTH = 191;

    public function handleLogin(Login $event): void
    {
        $logger = activity(self::LOG_NAME)
            ->event('login')
            ->withProperties($this->requestContext($event->guard) + ['remember' => $event->remember]);

        // کاربر هم «انجام‌دهنده» است و هم «موضوع» رویداد
        if ($event->user instanceof Model) {
            $logger->causedBy($event->user)->performedOn($event->user);
        }

        $logger->log('login');
    }

    /** رمز عبور عمداً ثبت نمی‌شود؛ فقط ایمیل واردشده و IP */
    public function handleFailed(Failed $event): void
    {
        $email = $event->credentials['email'] ?? null;

        // causer خالی: اگر کسی در گارد دیگری وارد باشد نباید به‌عنوان عامل تلاش ناموفق ثبت شود
        $logger = activity(self::LOG_NAME)
            ->event('login_failed')
            ->causedByAnonymous()
            ->withProperties($this->requestContext($event->guard) + [
                'email' => is_string($email) ? Str::limit($email, self::MAX_INPUT_LENGTH, '') : null,
            ]);

        // اگر ایمیل متعلق به کاربر موجود بود، روی همان کاربر ثبت شود تا تلاش‌های ناموفق هر حساب دیده شود
        if ($event->user instanceof Model) {
            $logger->performedOn($event->user);
        }

        $logger->log('login_failed');
    }

    /**
     * رمز درست ولی کد دومرحله‌ای (یا کد بازیابی) نادرست؛ لاراول برای این حالت رویدادی ندارد،
     * پس صفحه ورود پنل مستقیم این متد را صدا می‌زند. رمز درست بوده، پس این نشانه جدی‌تری از نفوذ است.
     */
    public function logTwoFactorFailure(Model $user, string $guard): void
    {
        activity(self::LOG_NAME)
            ->event('two_factor_failed')
            ->causedByAnonymous()
            ->performedOn($user)
            ->withProperties($this->requestContext($guard) + ['email' => $user->getAttribute('email')])
            ->log('two_factor_failed');
    }

    /**
     * @return array<string, string|null>
     */
    private function requestContext(?string $guard): array
    {
        return [
            'guard' => $guard,
            'ip' => request()->ip(),
            'user_agent' => Str::limit((string) request()->userAgent(), self::MAX_INPUT_LENGTH, ''),
        ];
    }
}
