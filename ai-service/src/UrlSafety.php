<?php

declare(strict_types=1);

namespace AvaAi;

/**
 * محافظ SSRF سرویس: آدرس پایه‌ی ارائه‌دهنده‌ی سفارشی فقط https و فقط به IP عمومی (نه داخل شبکه) مجاز است.
 *
 * چرا اینجا هم (نه فقط در پنل سایت): درخواست واقعی را همین سرویس می‌زند. IP یک بار ترجمه و بررسی می‌شود و همان IP
 * به curl پین می‌شود (CURLOPT_RESOLVE) تا بین بررسی و اتصال (DNS rebinding) عوض نشود. ریدایرکت هرگز دنبال نمی‌شود.
 */
final class UrlSafety
{
    /** پسوندهای نام میزبان که فقط داخل شبکه معنا دارند */
    private const INTERNAL_SUFFIXES = ['.localhost', '.local', '.internal', '.lan', '.home', '.corp', '.intranet'];

    /**
     * @param  (callable(string): list<string>)|null  $resolver  فقط برای آزمایش (ترجمه‌ی DNS جایگزین)
     * @return array{host: string, port: int, ip: string, base: string} base بدون / پایانی
     *
     * @throws \InvalidArgumentException پیام فارسی
     */
    public static function assertSafeHttpsBase(string $url, ?callable $resolver = null): array
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('آدرس پایه باید https معتبر و بدون نام کاربری باشد.');
        }
        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('آدرس پایه نباید پارامتر یا # داشته باشد.');
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $port = (int) ($parts['port'] ?? 443);

        if ($host === 'localhost' || ! str_contains($host, '.') && filter_var($host, FILTER_VALIDATE_IP) === false) {
            throw new \InvalidArgumentException('آدرس داخل شبکه مجاز نیست.');
        }
        foreach (self::INTERNAL_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                throw new \InvalidArgumentException('آدرس داخل شبکه مجاز نیست.');
            }
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($resolver !== null ? $resolver($host) : self::resolve($host));
        if ($ips === []) {
            throw new \InvalidArgumentException('نام میزبان ترجمه نشد.');
        }
        foreach ($ips as $ip) {
            // همه‌ی IPهای میزبان باید عمومی باشند؛ یکی داخلی کافی است که رد شود
            if (! self::isPublicIp($ip)) {
                throw new \InvalidArgumentException('آدرس داخل شبکه مجاز نیست.');
            }
        }

        return ['host' => $host, 'port' => $port, 'ip' => $ips[0], 'base' => rtrim(trim($url), '/')];
    }

    public static function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            // ::ffff:127.0.0.1 و مانند آن
            && ! str_starts_with(strtolower($ip), '::ffff:');
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        $ips = [];

        foreach ([DNS_A, DNS_AAAA] as $type) {
            foreach (@dns_get_record($host, $type) ?: [] as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                is_string($ip) && $ips[] = $ip;
            }
        }

        return array_values(array_unique($ips));
    }
}
