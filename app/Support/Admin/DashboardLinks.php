<?php

namespace App\Support\Admin;

use Closure;

/**
 * نقطه مرکزی لینک‌های داشبورد به بخش‌های دیگر پنل.
 * چرا جدا: ویجت‌ها فقط آدرس را می‌خوانند و از ساختار Resourceها بی‌خبرند؛ آدرس در provider پنل ثبت می‌شود.
 * مقدار می‌تواند Closure باشد تا آدرس برای هر کاربر در لحظه نمایش حساب شود
 * (دبیر به صف تأیید می‌رود و خبرنگار به فهرست خبرهای خودش)، نه یک بار هنگام بوت برنامه.
 */
final class DashboardLinks
{
    /** @var string|Closure(): (string|null)|null */
    private static string|Closure|null $pendingNewsUrl = null;

    /**
     * ثبت آدرس فهرست اخبار منتظر تأیید (رشته یا تابعی که آدرس برمی‌گرداند)
     *
     * @param  string|Closure(): (string|null)|null  $url
     */
    public static function registerPendingNewsUrl(string|Closure|null $url): void
    {
        self::$pendingNewsUrl = $url;
    }

    /** تا وصل نشده null است و کارت بدون لینک نمایش داده می‌شود */
    public static function pendingNews(): ?string
    {
        $url = self::$pendingNewsUrl;

        return $url instanceof Closure ? $url() : $url;
    }
}
