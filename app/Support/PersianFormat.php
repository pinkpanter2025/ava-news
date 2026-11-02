<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Morilog\Jalali\Jalalian;

/**
 * نمایش اعداد و تاریخ به‌صورت فارسی/شمسی.
 * چرا یک کلاس مشترک: همه ویجت‌ها و صفحه‌های پنل با یک قاعده یکسان فرمت می‌کنند و تکرار نمی‌شود.
 */
final class PersianFormat
{
    /** @var array<int, string> */
    private const DIGITS = [
        '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
        '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
    ];

    /** تبدیل ارقام لاتین هر متن یا عدد به ارقام فارسی */
    public static function digits(string|int|float $value): string
    {
        return strtr((string) $value, self::DIGITS);
    }

    /** عدد صحیح با جداکننده هزارگان و ارقام فارسی (۱٬۲۳۴) */
    public static function number(int|float $value, int $decimals = 0): string
    {
        $text = number_format($value, $decimals, '.', ',');

        return str_replace([',', '.'], ['٬', '٫'], self::digits($text));
    }

    /** تاریخ شمسی با ارقام فارسی، مثلاً ۱۴۰۵/۰۸/۱۲ */
    public static function date(?CarbonInterface $date, string $format = 'Y/m/d'): string
    {
        return $date === null ? '—' : self::digits(Jalalian::fromCarbon(Carbon::instance($date))->format($format));
    }

    /** تاریخ و ساعت شمسی، مثلاً ۱۴۰۵/۰۸/۱۲ ۱۴:۳۰ */
    public static function dateTime(?CarbonInterface $date): string
    {
        return self::date($date, 'Y/m/d H:i');
    }

    /** نام روز هفته و روز/ماه شمسی، مثلاً «شنبه ۰۸/۱۲» برای برچسب نمودار */
    public static function weekdayLabel(CarbonInterface $date): string
    {
        return self::date($date, 'l m/d');
    }

    /** زمان نسبی شمسی مثل «۳ ساعت قبل» */
    public static function ago(?CarbonInterface $date): string
    {
        return $date === null ? '—' : self::digits(Jalalian::fromCarbon(Carbon::instance($date))->ago());
    }
}
