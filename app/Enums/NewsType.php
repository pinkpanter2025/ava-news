<?php

namespace App\Enums;

/**
 * نوع خبر
 * مقدارها در دیتابیس به‌صورت رشته ذخیره می‌شوند تا افزودن مقدار جدید نیاز به تغییر ساختار جدول نداشته باشد.
 */
enum NewsType: string
{
    case Text = 'text';
    case Video = 'video';
    case Podcast = 'podcast';
    case Infographic = 'infographic';
}
