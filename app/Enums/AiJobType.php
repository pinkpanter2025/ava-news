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
}
