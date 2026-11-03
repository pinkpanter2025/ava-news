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

    /** برچسب فارسی برای پنل */
    public function label(): string
    {
        return match ($this) {
            self::Pending => 'در انتظار',
            self::Running => 'در حال اجرا',
            self::Completed => 'انجام شد',
            self::Failed => 'ناموفق',
        };
    }

    /** رنگ نشان وضعیت (همراه با متن، نه به‌تنهایی) */
    public function color(): string
    {
        return match ($this) {
            self::Pending => 'gray',
            self::Running => 'warning',
            self::Completed => 'success',
            self::Failed => 'danger',
        };
    }
}
