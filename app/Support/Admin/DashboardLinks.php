<?php

namespace App\Support\Admin;

/**
 * نقطه مرکزی لینک‌های داشبورد به بخش‌های دیگر پنل.
 * چرا جدا: Resource اخبار هنوز ساخته نشده؛ بعداً فقط کافی است آدرس فهرست اخبار با فیلتر «منتظر تأیید»
 * با registerPendingNewsUrl ثبت شود (مثلاً در provider پنل) و ویجت‌ها تغییر نمی‌کنند.
 */
final class DashboardLinks
{
    /** آدرس فهرست اخبار منتظر تأیید؛ تا وصل نشده null است و کارت بدون لینک نمایش داده می‌شود */
    private static ?string $pendingNewsUrl = null;

    /** TODO: پس از ساخت NewsResource این متد با آدرس فهرست (فیلتر status=pending) صدا زده شود */
    public static function registerPendingNewsUrl(?string $url): void
    {
        self::$pendingNewsUrl = $url;
    }

    public static function pendingNews(): ?string
    {
        return self::$pendingNewsUrl;
    }
}
