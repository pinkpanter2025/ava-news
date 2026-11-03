<?php

namespace App\Services\Media;

use RuntimeException;

/** خطای تصویر نامعتبر؛ پیام فارسی و قابل نمایش مستقیم به کاربر است */
class InvalidImageException extends RuntimeException
{
    public static function tooLarge(): self
    {
        return new self('حجم تصویر نباید بیشتر از ۵ مگابایت باشد.');
    }

    public static function unsupportedType(): self
    {
        return new self('فقط تصویر JPG، PNG یا WebP مجاز است.');
    }

    public static function unreadable(): self
    {
        return new self('فایل تصویر معتبر نیست یا خوانده نشد.');
    }

    public static function svgTooLarge(): self
    {
        return new self('حجم SVG نباید بیشتر از ۲۰۰ کیلوبایت باشد.');
    }

    public static function unsafeSvg(): self
    {
        return new self('فایل SVG معتبر نیست یا شامل کد ناامن است.');
    }

    public static function tooManyPixels(): self
    {
        return new self('ابعاد تصویر بیش از حد بزرگ است.');
    }
}
