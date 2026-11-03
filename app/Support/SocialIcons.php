<?php

namespace App\Support;

/** آیکون‌های آماده‌ی شبکه‌های اجتماعی (کلید ← نام فارسی) و کلید ویژه‌ی آیکون سفارشی */
final class SocialIcons
{
    public const CUSTOM = 'custom';

    /** @var array<string, string> */
    public const PRESETS = [
        'telegram' => 'تلگرام',
        'instagram' => 'اینستاگرام',
        'x' => 'ایکس',
        'eitaa' => 'ایتا',
        'bale' => 'بله',
        'rubika' => 'روبیکا',
        'aparat' => 'آپارات',
        'youtube' => 'یوتیوب',
        'linkedin' => 'لینکدین',
        'whatsapp' => 'واتساپ',
    ];

    /** @return array<string, string> برای Select فرم: آیکون‌های آماده + آپلود SVG */
    public static function options(): array
    {
        return self::PRESETS + [self::CUSTOM => 'آپلود SVG (آیکون دلخواه)'];
    }
}
