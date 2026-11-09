<?php

namespace App\Http\Middleware\Admin;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * پنل مدیریت هرگز نباید ایندکس شود.
 * چرا هدر و نه robots.txt: نوشتن آدرس محرمانه‌ی پنل در robots.txt آن را برای همه لو می‌دهد.
 */
class NoIndexAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');

        return $response;
    }
}
