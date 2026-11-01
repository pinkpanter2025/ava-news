<?php

namespace App\Enums;

/**
 * وضعیت پردازش آیتم RSS در خط تولید خبر
 * مقدارها در دیتابیس به‌صورت رشته ذخیره می‌شوند تا افزودن مقدار جدید نیاز به تغییر ساختار جدول نداشته باشد.
 */
enum RssItemStatus: string
{
    case New = 'new';
    case Processing = 'processing';
    case Processed = 'processed';
    case Failed = 'failed';
    case Skipped = 'skipped';
}
