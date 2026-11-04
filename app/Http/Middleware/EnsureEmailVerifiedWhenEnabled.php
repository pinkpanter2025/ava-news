<?php

namespace App\Http\Middleware;

use App\Support\EmailSwitch;
use Closure;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Symfony\Component\HttpFoundation\Response;

/**
 * تأیید ایمیل فقط وقتی لازم است که سرویس ایمیل روشن باشد (EMAIL_ENABLED).
 *
 * چرا: با ایمیل خاموش هیچ ایمیل تأییدی ارسال نمی‌شود و عضوی که قبلاً ثبت‌نام کرده (و تأییدنشده مانده)
 * برای همیشه از «ذخیره‌ها» و بقیه‌ی امکانات عضو بیرون می‌ماند. با ایمیل روشن، رفتار استاندارد verified برقرار است.
 */
class EnsureEmailVerifiedWhenEnabled extends EnsureEmailIsVerified
{
    public function handle($request, Closure $next, $redirectToRoute = null): Response
    {
        if (! EmailSwitch::enabled()) {
            return $next($request);
        }

        return parent::handle($request, $next, $redirectToRoute);
    }
}
