<?php

namespace App\Enums;

/**
 * وضعیت انتشار خبر
 * مقدارها در دیتابیس به‌صورت رشته ذخیره می‌شوند تا افزودن مقدار جدید نیاز به تغییر ساختار جدول نداشته باشد.
 */
enum NewsStatus: string
{
    case Draft = 'draft';
    case Pending = 'pending';
    case Scheduled = 'scheduled';
    case Published = 'published';
    case Rejected = 'rejected';

    /** برچسب فارسی برای پنل */
    public function label(): string
    {
        return match ($this) {
            self::Draft => 'پیش‌نویس',
            self::Pending => 'منتظر تأیید',
            self::Scheduled => 'زمان‌بندی‌شده',
            self::Published => 'منتشرشده',
            self::Rejected => 'ردشده',
        };
    }

    /** رنگ نشان (badge) در پنل؛ همراه متن نمایش داده می‌شود تا فقط به رنگ وابسته نباشیم */
    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Pending => 'warning',
            self::Scheduled => 'info',
            self::Published => 'success',
            self::Rejected => 'danger',
        };
    }

    /**
     * وضعیت‌هایی که خبر «زنده» حساب می‌شود یا قطعاً زنده خواهد شد و باید تصویر اصلی داشته باشد.
     *
     * @return list<self>
     */
    public static function liveStatuses(): array
    {
        return [self::Published, self::Scheduled];
    }

    /**
     * گزینه‌های انتخاب (مقدار => برچسب) برای فیلترها
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
