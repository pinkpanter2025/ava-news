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

    /** کلیدهای شناسه کاربر در اطلاعات ورود (پنل: email یا username؛ سایت عمومی: email) */
    private const IDENTIFIER_KEYS = ['email', 'username'];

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

    /**
     * رمز عبور عمداً ثبت نمی‌شود؛ فقط شناسه واردشده و IP.
     * پنل با ایمیل یا نام کاربری وارد می‌شود، پس هر کدام که وارد شده با نام خودش (email یا username) ثبت می‌شود.
     */
    public function handleFailed(Failed $event): void
    {
        // causer خالی: اگر کسی در گارد دیگری وارد باشد نباید به‌عنوان عامل تلاش ناموفق ثبت شود
        $logger = activity(self::LOG_NAME)
            ->event('login_failed')
            ->causedByAnonymous()
            ->withProperties($this->requestContext($event->guard) + $this->enteredIdentifier($event->credentials));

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
     * فقط کلیدهای شناسه از اطلاعات ورود برداشته می‌شوند (فهرست سفید)، تا رمز یا فیلد دیگری هرگز وارد لاگ نشود.
     *
     * @param  array<mixed>  $credentials
     * @return array<string, string|null>
     */
    private function enteredIdentifier(array $credentials): array
    {
        $identifier = [];

        foreach (self::IDENTIFIER_KEYS as $key) {
            if (array_key_exists($key, $credentials)) {
                $value = $credentials[$key];
                $identifier[$key] = is_string($value) ? Str::limit($value, self::MAX_INPUT_LENGTH, '') : null;
            }
        }

        // سازگاری با لاگ‌های قبلی: اگر هیچ شناسه‌ای نبود، کلید email خالی ثبت می‌شود
        return $identifier === [] ? ['email' => null] : $identifier;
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
