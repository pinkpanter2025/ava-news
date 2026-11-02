<?php

namespace App\Enums;

/**
 * آدرس‌های ویژه‌ی سایت که در منو می‌توان به آن‌ها لینک داد.
 * چرا enum مرکزی: مسیرهای ثابت سایت (خانه، آرشیو، ...) فقط یک جا نوشته شوند و فرم منو، اعتبارسنجی و سایت عمومی یکسان بمانند.
 * مقدار هر مورد همان مسیر داخلی است و در ستون url آیتم منو ذخیره می‌شود.
 */
enum SpecialMenuLink: string
{
    case Home = '/';
    case Archive = '/archive';
    case Multimedia = '/multimedia';
    case Newsletter = '/newsletter';

    /** برچسب فارسی برای فرم پنل */
    public function label(): string
    {
        return match ($this) {
            self::Home => 'صفحه اصلی',
            self::Archive => 'آرشیو',
            self::Multimedia => 'چندرسانه‌ای',
            self::Newsletter => 'خبرنامه',
        };
    }

    /**
     * گزینه‌های انتخاب (مسیر => برچسب)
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
