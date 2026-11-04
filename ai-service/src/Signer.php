<?php

declare(strict_types=1);

namespace AvaAi;

/**
 * امضای HMAC درخواست‌های بین سایت و سرویس (کلید مشترک).
 *
 * متن امضا: «زمان \n nonce \n روش \n مسیر+کوئری \n sha256(بدنه)». زمان محدود (پیش‌فرض ±۵ دقیقه) و هر nonce فقط یک بار
 * پذیرفته می‌شود (Store::consumeNonce)، پس درخواست شنودشده دوباره ارسال نمی‌شود. هر درخواست nonce تازه دارد؛
 * وگرنه دو درخواست یکسان در یک ثانیه (مثل دو بار پرسیدن وضعیت یک کار) امضای یکسان و «تکراری» می‌شدند.
 * همان کلاس در سایت اصلی هم برای امضا کردن استفاده می‌شود (یک الگوریتم، دو سمت).
 */
final class Signer
{
    public const HEADER_TIMESTAMP = 'X-Ava-Timestamp';

    public const HEADER_NONCE = 'X-Ava-Nonce';

    public const HEADER_SIGNATURE = 'X-Ava-Signature';

    public const MAX_SKEW_SECONDS = 300;

    public static function sign(string $secret, int $timestamp, string $nonce, string $method, string $pathWithQuery, string $body): string
    {
        return hash_hmac('sha256', self::message($timestamp, $nonce, $method, $pathWithQuery, $body), $secret);
    }

    /** @return array<string, string> */
    public static function headers(string $secret, string $method, string $pathWithQuery, string $body, ?int $timestamp = null, ?string $nonce = null): array
    {
        $timestamp ??= time();
        $nonce ??= bin2hex(random_bytes(12));

        return [
            self::HEADER_TIMESTAMP => (string) $timestamp,
            self::HEADER_NONCE => $nonce,
            self::HEADER_SIGNATURE => self::sign($secret, $timestamp, $nonce, $method, $pathWithQuery, $body),
        ];
    }

    public static function verify(string $secret, string $timestamp, string $nonce, string $signature, string $method, string $pathWithQuery, string $body, ?int $now = null): bool
    {
        // کلید خالی هرگز پذیرفته نمی‌شود (راه‌اندازی ناقص نباید سرویس را باز بگذارد)
        if ($secret === '' || ! ctype_digit($timestamp) || $signature === '' || preg_match('/^[a-f0-9]{16,64}$/', $nonce) !== 1) {
            return false;
        }

        if (abs(($now ?? time()) - (int) $timestamp) > self::MAX_SKEW_SECONDS) {
            return false;
        }

        return hash_equals(self::sign($secret, (int) $timestamp, $nonce, $method, $pathWithQuery, $body), $signature);
    }

    private static function message(int $timestamp, string $nonce, string $method, string $pathWithQuery, string $body): string
    {
        return $timestamp."\n".$nonce."\n".strtoupper($method)."\n".$pathWithQuery."\n".hash('sha256', $body);
    }
}
