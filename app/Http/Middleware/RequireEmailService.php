<?php

namespace App\Http\Middleware;

use App\Support\EmailSwitch;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * فراموشی رمز و تأیید ایمیل فقط وقتی سرویس ایمیل روشن است (EMAIL_ENABLED) کار می‌کنند؛ وگرنه این مسیرها ۴۰۴ می‌دهند.
 *
 * چرا middleware و نه حذف ویژگی از Fortify: اگر مسیرها با EMAIL_ENABLED=false اصلاً ثبت نشوند، فایل‌های مسیر
 * فرانت‌اند (Wayfinder: @/routes/password و @/routes/verification) ساخته نمی‌شوند و build و بررسی TypeScript
 * (محلی و GitHub) خراب می‌شود. مسیرها همیشه ثبت‌اند ولی بدون ایمیل بسته‌اند.
 */
class RequireEmailService
{
    /** نام مسیرهایی که به ایمیل واقعی نیاز دارند */
    private const EMAIL_ROUTES = [
        'password.request',
        'password.email',
        'password.reset',
        'password.update',
        'verification.notice',
        'verification.verify',
        'verification.send',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->route()?->getName();

        if (is_string($name) && in_array($name, self::EMAIL_ROUTES, true) && ! EmailSwitch::enabled()) {
            abort(404);
        }

        return $next($request);
    }
}
