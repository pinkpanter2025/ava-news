<?php

namespace App\Enums;

/**
 * منبع ثبت قیمت: دستی یا منبع خودکار
 * مقدارها در دیتابیس به‌صورت رشته ذخیره می‌شوند تا افزودن مقدار جدید نیاز به تغییر ساختار جدول نداشته باشد.
 */
enum PriceRecordSource: string
{
    case Manual = 'manual';
    case Source = 'source';
}
