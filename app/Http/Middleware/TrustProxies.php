<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;

/**
 * proxyهای مورد اعتماد از config (env: TRUSTED_PROXIES).
 *
 * چرا: پشت Nginx/بالانسر، بدون این تنظیم همه‌ی درخواست‌ها IP خود proxy را داشتند؛ سقف درخواست و قفل ورود
 * همه‌ی بازدیدکننده‌ها را یکی می‌دیدند و لاگ ورود IP واقعی را ثبت نمی‌کرد. بدون مقدار، به هیچ proxy اعتماد نمی‌شود
 * تا هیچ بازدیدکننده‌ای نتواند با هدر X-Forwarded-For جعلی IP خودش را عوض کند.
 */
class TrustProxies extends Middleware
{
    /** @return array<int, string>|string|null */
    protected function proxies()
    {
        $configured = trim((string) config('security.trusted_proxies', ''));

        if ($configured === '') {
            return null;
        }

        return $configured === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', $configured))));
    }
}
