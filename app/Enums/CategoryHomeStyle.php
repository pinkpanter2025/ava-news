<?php

namespace App\Enums;

/**
 * سبک نمایش بلوک یک دسته در صفحه اصلی.
 * مقدارها در دیتابیس رشته‌اند؛ ترتیب موارد همان ترتیب چرخش در حالت خودکار است.
 */
enum CategoryHomeStyle: string
{
    /** خبر شاخص بزرگ + فهرست ۴ خبر */
    case FeaturedList = 'featured_list';

    /** خبر بزرگ + دو کارت بلند */
    case HeroCards = 'hero_cards';

    /** چهار کارت هم‌اندازه در یک ردیف */
    case RowCards = 'row_cards';

    /** یک خبر بزرگ + چهار کاشی کوچک */
    case Mosaic = 'mosaic';

    /** فهرست دوستونه‌ی فشرده بدون تصویر بزرگ */
    case ListColumns = 'list_columns';

    public function label(): string
    {
        return match ($this) {
            self::FeaturedList => 'خبر شاخص + فهرست',
            self::HeroCards => 'خبر بزرگ + دو کارت بلند',
            self::RowCards => 'چهار کارت در یک ردیف',
            self::Mosaic => 'خبر بزرگ + چهار کاشی',
            self::ListColumns => 'فهرست دوستونه',
        };
    }

    /** @return array<string, string> مقدار ← برچسب برای انتخاب در پنل */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
