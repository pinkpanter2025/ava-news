<?php

namespace App\Support;

/**
 * انتخاب متن فارسی یا انگلیسی بر اساس زبان فعلی درخواست.
 *
 * چرا یک جا: پیام‌های اندک سمت سرور (خطای کپچا، تأیید خبرنامه و ...) برای هر دو نسخه‌ی سایت لازم‌اند
 * و نباید در هر کنترلر شرط زبان تکرار شود. متن‌های رابط کاربری در فایل‌های زبان فرانت‌اند هستند.
 */
final class SiteText
{
    public static function isEnglish(): bool
    {
        return app()->getLocale() === 'en';
    }

    public static function pick(string $fa, string $en): string
    {
        return self::isEnglish() ? $en : $fa;
    }
}
