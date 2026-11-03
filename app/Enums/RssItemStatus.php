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

    /** برچسب فارسی وضعیت برای پنل */
    public function label(): string
    {
        return match ($this) {
            self::New => 'جدید',
            self::Processing => 'در حال پردازش',
            self::Processed => 'پردازش شد',
            self::Failed => 'ناموفق',
            self::Skipped => 'رد شد',
        };
    }

    /** رنگ نشان وضعیت در پنل (همراه با متن، نه به‌تنهایی) */
    public function color(): string
    {
        return match ($this) {
            self::New => 'info',
            self::Processing => 'warning',
            self::Processed => 'success',
            self::Failed => 'danger',
            self::Skipped => 'gray',
        };
    }
}
