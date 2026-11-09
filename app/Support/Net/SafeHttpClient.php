<?php

namespace App\Support\Net;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * خواندن امن یک آدرس بیرونی (RSS و منبع قیمت): محافظ SSRF در هر پرش، timeout، سقف حجم و سقف ریدایرکت.
 *
 * چرا ریدایرکت دستی: ریدایرکت خودکار می‌توانست از آدرس عمومی به آدرس داخلی برود؛ اینجا هر پرش دوباره بررسی می‌شود.
 * چرا CURLOPT_RESOLVE: اتصال واقعی به همان IPای می‌رود که بررسی شد (جلوگیری از DNS rebinding).
 */
final class SafeHttpClient
{
    public const TIMEOUT_SECONDS = 8;

    public const CONNECT_TIMEOUT_SECONDS = 4;

    public const MAX_BYTES = 2_097_152;

    public const MAX_REDIRECTS = 3;

    /** دسته‌بندی ساده‌ی خطا برای مدیر (نه متن خام کتابخانه که ممکن است آدرس داخلی را لو بدهد) */
    private static function describe(Throwable $exception): string
    {
        $text = strtolower($exception->getMessage());

        return match (true) {
            str_contains($text, 'ssl') || str_contains($text, 'certificate') => 'خطای گواهی امنیتی (SSL) سایت مقصد.',
            str_contains($text, 'resolve') || str_contains($text, 'dns') => 'نام سایت مقصد پیدا نشد (خطای DNS).',
            str_contains($text, 'timed out') || str_contains($text, 'timeout') => 'زمان پاسخ سایت مقصد تمام شد.',
            default => 'درخواست انجام نشد (خطای شبکه یا پاسخ نامعتبر).',
        };
    }

    /**
     * @return array{status: int, body: string, url: string}
     *
     * @throws UnsafeUrlException آدرس ناامن
     * @throws RuntimeException خطای شبکه یا پاسخ نامعتبر (پیام فارسی)
     */
    public static function get(string $url): array
    {
        $current = trim($url);

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = UrlGuard::assertPublicHttpUrl($current);

            try {
                $response = Http::timeout(self::TIMEOUT_SECONDS)
                    ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                    ->withHeaders(['User-Agent' => 'AvaNewsBot/1.0', 'Accept' => 'application/rss+xml, application/atom+xml, application/xml, text/xml, */*;q=0.5'])
                    ->withOptions([
                        'allow_redirects' => false,
                        'curl' => [
                            CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$target['ip']}"],
                        ],
                        // دانلود بیش از سقف حجم قطع می‌شود (قبل از پر شدن حافظه). Guzzle جدید CURLOPT_PROGRESSFUNCTION را
                        // نمی‌پذیرد؛ باید از گزینه‌ی progress استفاده شود و استثنای آن انتقال را قطع می‌کند
                        'progress' => static function ($downloadTotal, $downloaded): void {
                            if ($downloaded > self::MAX_BYTES) {
                                throw new RuntimeException('حجم پاسخ بیش از حد مجاز است.');
                            }
                        },
                    ])
                    ->get($current);
            } catch (ConnectionException) {
                throw new RuntimeException('اتصال به آدرس ممکن نشد یا زمان پاسخ تمام شد.');
            } catch (RuntimeException $exception) {
                // پیام فارسی خودمان (مثلاً سقف حجم) بی‌تغییر بالا می‌رود
                throw $exception;
            } catch (Throwable $exception) {
                // علت واقعی فقط در لاگ؛ در پنل دسته‌ی خطا (برای مدیر قابل‌فهم) نمایش داده می‌شود
                Log::warning('HTTP request failed', ['host' => $target['host'], 'class' => $exception::class, 'error' => mb_substr($exception->getMessage(), 0, 200)]);
                throw new RuntimeException(self::describe($exception));
            }

            $status = $response->status();

            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                $location = $response->header('Location');
                if ($location === '') {
                    throw new RuntimeException('ریدایرکت بدون مقصد است.');
                }
                $current = self::absolute($current, $location);

                continue;
            }

            if (strlen($response->body()) > self::MAX_BYTES) {
                throw new RuntimeException('حجم پاسخ بیش از حد مجاز است.');
            }

            return ['status' => $status, 'body' => $response->body(), 'url' => $current];
        }

        throw new RuntimeException('تعداد ریدایرکت‌ها بیش از حد مجاز است.');
    }

    /** مقصد نسبی ریدایرکت را نسبت به آدرس فعلی مطلق می‌کند؛ نتیجه دوباره از UrlGuard می‌گذرد */
    private static function absolute(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }

        $parts = parse_url($base);
        $scheme = $parts['scheme'] ?? 'http';
        $origin = $scheme.'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');

        if (str_starts_with($location, '//')) {
            return $scheme.':'.$location;
        }
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        $dir = rtrim(dirname($parts['path'] ?? '/'), '/');

        return $origin.$dir.'/'.$location;
    }
}
