<?php

namespace App\Enums;

/**
 * نوع تبلیغ: تصویر یا کد
 * مقدارها در دیتابیس به‌صورت رشته ذخیره می‌شوند تا افزودن مقدار جدید نیاز به تغییر ساختار جدول نداشته باشد.
 */
enum AdSlotType: string
{
    case Image = 'image';
    case Code = 'code';
}
