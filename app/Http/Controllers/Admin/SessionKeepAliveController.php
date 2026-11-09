<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Admin\LogoutIdleAdmin;
use App\Services\Auth\AdminSecurity;
use Illuminate\Http\JsonResponse;

/**
 * درخواست‌های سبک اسکریپت نشست پنل (resources: public/js/admin/session-guard.js).
 *
 * - keepalive: اسکریپت فقط وقتی کاربر در صفحه فعالیت داشته (تایپ، کلیک، حرکت موس، اسکرول) آن را می‌فرستد؛
 *   پس کاربرِ فعال هرگز خارج نمی‌شود ولی پنلِ رهاشده بعد از مدت تعیین‌شده خارج می‌شود.
 * - token: بعد از ورود دوباره در پنجره‌ی کوچک (وقتی نشست منقضی شده بود)، توکن CSRF تازه را به صفحه می‌دهد تا
 *   ذخیره‌ی معلق بدون خطای ۴۱۹ و بدون از دست رفتن فرم دوباره فرستاده شود.
 */
class SessionKeepAliveController extends Controller
{
    public function __construct(private readonly AdminSecurity $security) {}

    public function keepAlive(): JsonResponse
    {
        LogoutIdleAdmin::markActive();

        return $this->state();
    }

    public function token(): JsonResponse
    {
        return response()->json(['token' => csrf_token()] + (array) $this->state()->getData(true), 200, ['Cache-Control' => 'no-store']);
    }

    private function state(): JsonResponse
    {
        $idle = $this->security->idleMinutes();

        return response()->json([
            'ok' => true,
            'idle_seconds' => $idle * 60,
            'remaining_seconds' => LogoutIdleAdmin::secondsLeft($idle),
        ], 200, ['Cache-Control' => 'no-store']);
    }
}
