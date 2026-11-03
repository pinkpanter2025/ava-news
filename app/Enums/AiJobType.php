<?php

namespace App\Enums;

/**
 * نوع کار هوش مصنوعی
 * مقدارها در دیتابیس به‌صورت رشته ذخیره می‌شوند تا افزودن مقدار جدید نیاز به تغییر ساختار جدول نداشته باشد.
 */
enum AiJobType: string
{
    case Rewrite = 'rewrite';
    case Translate = 'translate';
    case Seo = 'seo';

    /** برچسب فارسی برای پنل */
    public function label(): string
    {
        return match ($this) {
            self::Rewrite => 'بازنویسی',
            self::Translate => 'ترجمه',
            self::Seo => 'سئو',
        };
    }
}
