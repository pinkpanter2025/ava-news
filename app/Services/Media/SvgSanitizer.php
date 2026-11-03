<?php

namespace App\Services\Media;

use enshrined\svgSanitize\Sanitizer;

/**
 * پاک‌سازی SVG آپلودی (لوگو و favicon).
 *
 * SVG کد است نه تصویر ساده: می‌تواند script، رویداد onload، javascript:، foreignObject و ارجاع بیرونی داشته باشد (XSS).
 * پس: سقف حجم، رد DOCTYPE/ENTITY، پاک‌سازی با کتابخانه‌ی enshrined/svg-sanitize (حذف ارجاع بیرونی هم فعال)،
 * و یک بررسی نهایی مستقل روی خروجی؛ هر چیز مشکوک رد می‌شود، نه «تعمیر».
 */
class SvgSanitizer
{
    /** سقف حجم (بایت) */
    public const MAX_BYTES = 200 * 1024;

    /** الگوهایی که بعد از پاک‌سازی هم نباید در خروجی بمانند (دفاع در عمق) */
    private const FORBIDDEN_AFTER_CLEANING = [
        '/<\s*script/i', '/<\s*foreignObject/i', '/<\s*iframe/i', '/<\s*embed/i', '/<\s*object/i',
        '/\bon[a-z]+\s*=/i', '/javascript\s*:/i', '/data\s*:\s*text\/html/i', '/<!ENTITY/i', '/<!DOCTYPE/i',
    ];

    /**
     * @return string SVG پاک‌سازی‌شده
     *
     * @throws InvalidImageException
     */
    public function sanitize(string $svg): string
    {
        if ($svg === '' || strlen($svg) > self::MAX_BYTES) {
            throw InvalidImageException::svgTooLarge();
        }

        if (! mb_check_encoding($svg, 'UTF-8') || stripos($svg, '<svg') === false || preg_match('/<!ENTITY/i', $svg) === 1) {
            throw InvalidImageException::unsafeSvg();
        }

        $sanitizer = new Sanitizer;
        $sanitizer->removeRemoteReferences(true);
        $sanitizer->minify(true);

        $clean = $sanitizer->sanitize($svg);

        if (! is_string($clean) || trim($clean) === '' || stripos($clean, '<svg') === false) {
            throw InvalidImageException::unsafeSvg();
        }

        foreach (self::FORBIDDEN_AFTER_CLEANING as $pattern) {
            if (preg_match($pattern, $clean) === 1) {
                throw InvalidImageException::unsafeSvg();
            }
        }

        return $clean;
    }
}
