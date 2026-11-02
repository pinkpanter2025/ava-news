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

    /**
     * زمان باقی‌مانده تا یک تاریخ آینده، مثل «۲ ساعت و ۱۰ دقیقه مانده» یا «۱ روز و ۳ ساعت مانده».
     * چرا دستی و نه ago()/diffForHumans: عبارت دقیق ساعت و دقیقه لازم است و متن آماده کتابخانه گرد می‌کند.
     */
    public static function remaining(CarbonInterface $until, ?CarbonInterface $from = null): string
    {
        $from ??= Carbon::now();
        if (! $until->greaterThan($from)) {
            return 'منقضی شده';
        }

        $minutes = (int) floor($from->diffInMinutes($until));

        $days = intdiv($minutes, 1440);
        $hours = intdiv($minutes % 1440, 60);
        $rest = $minutes % 60;

        $parts = [];
        if ($days > 0) {
            $parts[] = self::digits($days).' روز';
        }
        if ($hours > 0) {
            $parts[] = self::digits($hours).' ساعت';
        }
        // وقتی روز دارد دقیقه نشان داده نمی‌شود تا متن شلوغ نشود
        if ($rest > 0 && $days === 0) {
            $parts[] = self::digits($rest).' دقیقه';
        }

        return ($parts === [] ? 'کمتر از یک دقیقه' : implode(' و ', $parts)).' مانده';
    }

    /** زمان نسبی شمسی مثل «۳ ساعت قبل» */
    public static function ago(?CarbonInterface $date): string
    {
        return $date === null ? '—' : self::digits(Jalalian::fromCarbon(Carbon::instance($date))->ago());
    }
}
