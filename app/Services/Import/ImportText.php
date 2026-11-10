<?php

namespace App\Services\Import;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * یکسان‌سازی متن واردشده از بکاپ: «ی» و «ک» عربی ← فارسی، حذف نویسه‌های نامرئی و فاصله‌های اضافه، تبدیل تاریخ.
 * چرا جدا: همه‌ی انواع داده (خبر، دسته، برچسب، نظر، صفحه) یک قاعده‌ی یکسان لازم دارند و باید جدا از دیتابیس تست شوند.
 */
final class ImportText
{
    /** نویسه‌های نامرئی که نباید بمانند (نیم‌فاصله U+200C عمداً نیست: بخشی از املای فارسی است) */
    private const INVISIBLE = ["\u{200B}", "\u{200D}", "\u{200E}", "\u{200F}", "\u{FEFF}", "\u{00AD}"];

    /** «ي»، «ى» و «ك» عربی به شکل فارسی */
    public static function letters(string $text): string
    {
        $text = str_replace(self::INVISIBLE, '', $text);

        return strtr($text, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک']);
    }

    /** متن تک‌خطی: بدون تگ، موجودیت‌ها باز، فاصله‌ها (و خط جدید) یکی */
    public static function line(?string $text): string
    {
        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[\s\x{00A0}]+/u', ' ', self::letters($text));

        return trim($text);
    }

    /**
     * HTML: فقط بخش‌های متنی (بیرون از تگ‌ها) یکسان می‌شوند تا آدرس لینک‌ها و ویژگی‌ها دست نخورد.
     */
    public static function html(?string $html): string
    {
        $parts = preg_split('/(<!--.*?-->|<[^>]*>)/su', (string) $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($parts === false) {
            return trim((string) $html);
        }

        $out = '';
        foreach ($parts as $part) {
            $out .= str_starts_with($part, '<') ? $part : (string) preg_replace('/[ \t\x{00A0}]{2,}/u', ' ', self::letters($part));
        }

        return trim($out);
    }

    /** کلید مقایسه‌ی نام‌ها: بدون فاصله، نیم‌فاصله و اعراب (فتحه، همزه‌ی روی هاء و …)، ی/ک یکسان، حروف کوچک */
    public static function key(?string $text): string
    {
        return mb_strtolower((string) preg_replace('/[\s\x{200C}\x{00A0}\p{M}]+/u', '', self::line($text)));
    }

    /** تاریخ ISO (UTC با Z) یا هر قالب قابل‌خواندن ← زمان محلی برنامه؛ نامعتبر = null */
    public static function date(?string $value): ?CarbonImmutable
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->setTimezone((string) config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }
}
