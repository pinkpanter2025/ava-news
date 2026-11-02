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

    /** برچسب فارسی برای پنل */
    public function label(): string
    {
        return match ($this) {
            self::Text => 'متنی',
            self::Video => 'ویدیو',
            self::Podcast => 'پادکست',
            self::Infographic => 'اینفوگرافیک',
        };
    }

    /**
     * گزینه‌های انتخاب (مقدار => برچسب) برای فرم و فیلتر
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
