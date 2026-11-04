<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * زبان سایت عمومی را از روی مسیر تعیین می‌کند: مسیرهای /en انگلیسی و بقیه فارسی‌اند.
 *
 * چرا صریح برای فارسی هم: مقدار پیش‌فرض APP_LOCALE در هر محیط ممکن است فرق کند
 * و سایت فارسی نباید به آن وابسته باشد. کنترلرها و سرویس‌ها فقط app()->getLocale() را می‌خوانند.
 */
class SetSiteLocale
{
    public const LOCALES = ['fa', 'en'];

    public function handle(Request $request, Closure $next, string $locale = 'fa'): Response
    {
        app()->setLocale(in_array($locale, self::LOCALES, true) ? $locale : 'fa');

        return $next($request);
    }

    /** زبان یک درخواست بدون route (مثل ۴۰۴) از روی پیشوند مسیر */
    public static function localeForRequest(Request $request): string
    {
        return $request->is('en', 'en/*') ? 'en' : 'fa';
    }
}
