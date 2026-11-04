<?php

namespace App\Services\Prices;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use Symfony\Component\CssSelector\CssSelectorConverter;
use Throwable;

/**
 * بیرون کشیدن یک عدد از پاسخ منبع قیمت: JSON با مسیر نقطه‌ای یا HTML با انتخابگر CSS.
 *
 * چرا بدون اجرای کد: مسیر و انتخابگر فقط داده‌اند؛ هیچ عبارتی از منبع یا پنل اجرا نمی‌شود.
 */
class PriceExtractor
{
    /** @throws RuntimeException پیام فارسی خطا */
    public function extract(string $body, string $format, string $path): float
    {
        $raw = $format === 'html' ? $this->fromHtml($body, $path) : $this->fromJson($body, $path);

        return $this->toNumber($raw);
    }

    private function fromJson(string $body, string $path): mixed
    {
        $data = json_decode($body, true);

        if (! is_array($data) && ! is_numeric($data)) {
            throw new RuntimeException('پاسخ منبع JSON معتبر نیست.');
        }

        $value = $path === '' ? $data : data_get($data, $path);

        if ($value === null || is_array($value)) {
            throw new RuntimeException('مسیر داده در پاسخ پیدا نشد.');
        }

        return $value;
    }

    private function fromHtml(string $body, string $selector): string
    {
        if ($selector === '') {
            throw new RuntimeException('انتخابگر CSS تعریف نشده است.');
        }

        try {
            $xpath = (new CssSelectorConverter)->toXPath($selector);
        } catch (Throwable) {
            throw new RuntimeException('انتخابگر CSS معتبر نیست.');
        }

        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        // پیشوند XML تا UTF-8 فارسی درست خوانده شود
        $document->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $nodes = (new DOMXPath($document))->query($xpath);

        if ($nodes === false || $nodes->length === 0) {
            throw new RuntimeException('عنصر مورد نظر در صفحه پیدا نشد.');
        }

        $node = $nodes->item(0);

        return $node instanceof DOMElement ? $node->textContent : '';
    }

    /** عدد را از متن فارسی/انگلیسی با جداکننده‌ی هزارگان بیرون می‌کشد */
    public function toNumber(mixed $raw): float
    {
        $text = strtr((string) $raw, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٬' => '', ',' => '', '٫' => '.', ' ' => '', "\u{00A0}" => '',
        ]);

        if (preg_match('/\d+(?:\.\d+)?/', $text, $match) !== 1) {
            throw new RuntimeException('مقدار عددی در پاسخ پیدا نشد.');
        }

        return (float) $match[0];
    }
}
