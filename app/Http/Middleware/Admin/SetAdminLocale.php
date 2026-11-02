<?php

namespace App\Http\Middleware\Admin;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * پنل مدیریت همیشه فارسی است، مستقل از زبان سایت عمومی (که فارسی/انگلیسی عوض می‌شود).
 * جهت راست‌چین هم از ترجمه فارسی Filament (layout.direction = rtl) خوانده می‌شود.
 */
class SetAdminLocale
{
    public const LOCALE = 'fa';

    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale(self::LOCALE);

        return $next($request);
    }
}
