<?php

namespace App\Support;

/**
 * یکسان‌سازی و سنجش مسیرهای ریدایرکت و لاگ ۴۰۴.
 *
 * مسیرها «رمزگشایی‌شده» (UTF-8 خوانا، مثل /news/12/درباره-ما) ذخیره و مقایسه می‌شوند، چون نامک فارسی در درخواست
 * به‌صورت درصدی (%D8...) می‌آید. بدون یکسان‌سازی، یک آدرس به چند شکل ذخیره می‌شد و ریدایرکت پیدا نمی‌شد.
 */
final class RedirectPath
{
    /** سقف طول مسیر (ستون‌ها ۵۰۰ نویسه‌اند) */
    public const MAX_LENGTH = 500;

    /**
     * مسیرهایی که ریدایرکت یا لاگ ۴۰۴ برایشان معنا ندارد یا خطرناک است (فایل‌های استاتیک، Livewire، سلامت، کپچا، لغو خبرنامه).
     *
     * @var list<string>
     */
    public const RESERVED_PREFIXES = [
        '/livewire', '/storage', '/build', '/fonts', '/css', '/js', '/vendor', '/up', '/captcha', '/newsletter/unsubscribe',
        '/_ignition', '/sanctum',
    ];

    /**
     * مسیر خام درخواست یا ورودی دبیر را به شکل استاندارد درمی‌آورد: بدون query و fragment، رمزگشایی‌شده،
     * با یک اسلش ابتدایی، بدون اسلش تکراری و بدون اسلش انتهایی (به‌جز ریشه).
     * ورودی غیرمسیر (مثلاً آدرس کامل) هم فقط بخش مسیرش را می‌دهد.
     */
    public static function normalize(string $raw): string
    {
        $path = trim($raw);

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $path) === 1) {
            $path = (string) parse_url($path, PHP_URL_PATH);
        }

        $path = (string) preg_replace('/[?#].*$/s', '', $path);
        $path = rawurldecode($path);
        $path = '/'.ltrim((string) preg_replace('#/{2,}#', '/', $path), '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    /** آیا مسیر قابل ذخیره است؟ (UTF-8 معتبر، بدون نویسه‌ی کنترلی، طول مجاز) */
    public static function isStorable(string $path): bool
    {
        return $path !== ''
            && mb_strlen($path) <= self::MAX_LENGTH
            && mb_check_encoding($path, 'UTF-8')
            && preg_match('/[\x00-\x1F\x7F]/', $path) !== 1
            && str_starts_with($path, '/');
    }

    /** آیا مسیر با یکی از پیشوندهای رزروشده یا مسیر محرمانه‌ی پنل شروع می‌شود؟ */
    public static function isReserved(string $path): bool
    {
        $lower = mb_strtolower($path);

        foreach (self::RESERVED_PREFIXES as $prefix) {
            if ($lower === $prefix || str_starts_with($lower, $prefix.'/')) {
                return true;
            }
        }

        $panel = AdminPanelPath::resolve();

        return $panel !== null && $panel !== '' && (mb_strtolower($path) === '/'.mb_strtolower($panel) || str_starts_with(mb_strtolower($path), '/'.mb_strtolower($panel).'/'));
    }

    /** مسیر را برای هدر Location درصدی‌کدگذاری می‌کند (نامک فارسی در هدر باید ASCII باشد) */
    public static function encode(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }
}
