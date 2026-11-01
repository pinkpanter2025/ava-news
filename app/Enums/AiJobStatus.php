<?php

namespace App\Enums;

/**
 * وضعیت اجرای کار هوش مصنوعی
 * مقدارها در دیتابیس به‌صورت رشته ذخیره می‌شوند تا افزودن مقدار جدید نیاز به تغییر ساختار جدول نداشته باشد.
 */
enum AiJobStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
}
