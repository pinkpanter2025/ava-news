<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Str;

/**
 * ساخت نامک (slug) برای آدرس‌ها.
 * چرا کلاس جدا: خبر، برچسب و دسته‌ها همه به یک قاعده یکسان نیاز دارند و باید جدا از Filament تست شوند.
 */
final class Slug
{
    /** سقف طول نامک (ستون‌های slug_fa/slug_en حداکثر ۱۹۱ نویسه‌اند) */
    public const MAX_LENGTH = 120;

    /** ارقام فارسی و عربی که در آدرس به ارقام لاتین تبدیل می‌شوند تا آدرس یک‌دست بماند */
    private const DIGITS = [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ];

    /**
     * نامک فارسی: حروف فارسی حفظ می‌شود، «ي» و «ك» عربی به «ی» و «ک» تبدیل می‌شود،
     * فاصله و نیم‌فاصله خط تیره می‌شود و علائم نگارشی حذف می‌گردد.
     */
    public static function persian(string $text): string
    {
        $text = strtr($text, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ە' => 'ه', 'ة' => 'ه']);
        $text = strtr($text, self::DIGITS);

        // نیم‌فاصله، فاصله‌های مختلف و کشیده (ـ) به جداکننده تبدیل می‌شوند؛ حرکات (اعراب) با فیلتر بعدی حذف می‌شود
        $text = (string) preg_replace('/[\x{200C}\x{200D}\x{0640}\s_]+/u', '-', $text);

        // فقط حرف و عدد (هر زبان) و خط تیره؛ همه علائم نگارشی فارسی و لاتین حذف می‌شود
        $text = (string) preg_replace('/[^\p{L}\p{N}-]+/u', '', $text);

        return self::finish(mb_strtolower($text));
    }

    /** نامک انگلیسی با حروف لاتین */
    public static function english(string $text): string
    {
        return self::finish(Str::slug($text, '-', 'en'));
    }

    /**
     * اگر نامک پایه قبلاً گرفته شده باشد، پسوند عددی (-۲، -۳ و ...) اضافه می‌کند تا یکتا شود.
     *
     * @param  Closure(string): bool  $exists  آیا این نامک قبلاً استفاده شده است؟
     */
    public static function unique(string $base, Closure $exists): string
    {
        if ($base === '' || ! $exists($base)) {
            return $base;
        }

        $suffix = 2;
        // پسوند عددی به طول مجاز اضافه می‌شود، پس پایه کمی کوتاه‌تر می‌شود تا از سقف ستون نگذرد
        $trimmedBase = rtrim(mb_substr($base, 0, self::MAX_LENGTH - 6), '-');

        while ($exists($trimmedBase.'-'.$suffix)) {
            $suffix++;
        }

        return $trimmedBase.'-'.$suffix;
    }

    /** خط‌های تیره تکراری و کناری حذف و طول محدود می‌شود */
    private static function finish(string $slug): string
    {
        $slug = trim((string) preg_replace('/-{2,}/', '-', $slug), '-');

        return rtrim(mb_substr($slug, 0, self::MAX_LENGTH), '-');
    }
}
