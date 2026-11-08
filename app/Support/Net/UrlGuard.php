<?php

namespace App\Support\Net;

use Closure;

/**
 * محافظ SSRF برای آدرس‌هایی که سرور از طرف دبیر می‌خواند (RSS، منبع قیمت).
 *
 * قواعد: فقط http/https، بدون نام کاربری و رمز در آدرس، فقط پورت‌های ۸۰ و ۴۴۳، و میزبان باید فقط به IP عمومی ترجمه شود.
 * چرا همه IPهای DNS بررسی می‌شوند: مهاجم می‌تواند نامی بسازد که یکی از جواب‌هایش 127.0.0.1 یا 169.254.169.254 (متادیتای ابر) باشد.
 * IP تأییدشده برگردانده می‌شود تا درخواست واقعی همان IP را بگیرد (جلوگیری از DNS rebinding بین بررسی و اتصال).
 */
final class UrlGuard
{
    /** پورت‌های مجاز؛ سرویس‌های داخلی معمولاً روی پورت‌های دیگر هستند */
    private const ALLOWED_PORTS = [80, 443];

    /** تعداد تلاش و فاصله‌ی ترجمه‌ی DNS (میلی‌ثانیه) */
    private const DNS_ATTEMPTS = 3;

    private const DNS_RETRY_MS = 300;

    /** پسوندهای نام میزبان که فقط داخل شبکه معنا دارند */
    private const INTERNAL_SUFFIXES = ['.localhost', '.local', '.internal', '.lan', '.home', '.corp', '.intranet'];

    /** بازه‌های IPv4 که PHP در FILTER_FLAG_NO_PRIV/RES_RANGE پوشش نمی‌دهد (CGNAT، benchmark، IETF، multicast و ...) */
    private const EXTRA_BLOCKED_V4 = [
        '100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    /** @var (Closure(string): list<string>)|null جایگزین ترجمه DNS (فقط برای تست) */
    private static ?Closure $resolver = null;

    /**
     * @param  (Closure(string): list<string>)|null  $resolver  تابعی که نام میزبان را به فهرست IP ترجمه می‌کند؛ null یعنی DNS واقعی
     */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * آدرس را می‌سنجد و میزبان/پورت/IP تأییدشده را برمی‌گرداند.
     *
     * @return array{scheme: string, host: string, port: int, ip: string}
     *
     * @throws UnsafeUrlException
     */
    public static function assertPublicHttpUrl(string $url): array
    {
        $url = trim($url);

        if ($url === '' || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            throw new UnsafeUrlException('آدرس نامعتبر است.');
        }

        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new UnsafeUrlException('آدرس نامعتبر است.');
        }

        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new UnsafeUrlException('فقط آدرس http یا https مجاز است.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeUrlException('آدرس نباید نام کاربری یا رمز داشته باشد.');
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if (! in_array($port, self::ALLOWED_PORTS, true)) {
            throw new UnsafeUrlException('فقط پورت ۸۰ و ۴۴۳ مجاز است.');
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $isDotless = ! str_contains($host, '.') && ! str_contains($host, ':');
        if ($host === 'localhost' || self::hasInternalSuffix($host) || $isDotless) {
            throw new UnsafeUrlException('آدرس داخل شبکه مجاز نیست.');
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : self::resolve($host);
        if ($ips === []) {
            throw new UnsafeUrlException('نام میزبان پیدا نشد.');
        }

        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                throw new UnsafeUrlException('آدرس داخل شبکه یا رزروشده است و مجاز نیست.');
            }
        }

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    /** آیا IP عمومی و قابل‌مسیریابی در اینترنت است؟ */
    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        $packed = inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 16) {
            return self::isPublicV6($packed);
        }

        return self::isPublicV4($ip);
    }

    private static function isPublicV4(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $long = ip2long($ip);
        if ($long === false) {
            return false;
        }

        foreach (self::EXTRA_BLOCKED_V4 as $cidr) {
            [$base, $bits] = explode('/', $cidr);
            $mask = -1 << (32 - (int) $bits);
            if (($long & $mask) === (ip2long($base) & $mask)) {
                return false;
            }
        }

        return true;
    }

    /** @param  string  $packed  آدرس IPv6 در قالب باینری ۱۶ بایتی */
    private static function isPublicV6(string $packed): bool
    {
        // IPv4-mapped (::ffff:a.b.c.d) و NAT64 (64:ff9b::/96): IPv4 داخلی را می‌شود پشت IPv6 پنهان کرد
        $isMapped = str_starts_with($packed, str_repeat("\0", 10)."\xff\xff");
        $isNat64 = str_starts_with($packed, "\x00\x64\xff\x9b".str_repeat("\0", 8));
        if ($isMapped || $isNat64) {
            $v4 = inet_ntop(substr($packed, 12));

            return $v4 !== false && self::isPublicV4($v4);
        }

        if ($packed === str_repeat("\0", 16) || $packed === str_repeat("\0", 15)."\x01") {
            return false; // :: و ::1
        }

        $first = ord($packed[0]);
        $second = ord($packed[1]);

        // fc00::/7 (ULA)، fe80::/10 (link-local)، fec0::/10 (site-local قدیمی)، ff00::/8 (multicast)
        if (($first & 0xFE) === 0xFC || ($first === 0xFE && ($second & 0xC0) !== 0) || $first === 0xFF) {
            return false;
        }

        // 2001:db8::/32 (مستندات)
        return ! ($first === 0x20 && $second === 0x01 && ord($packed[2]) === 0x0D && ord($packed[3]) === 0xB8);
    }

    private static function hasInternalSuffix(string $host): bool
    {
        foreach (self::INTERNAL_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * ترجمه DNS به همه IPهای IPv4 و IPv6.
     *
     * @return list<string>
     */
    private static function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            return (self::$resolver)($host);
        }

        // چرا چند تلاش: DNS ویندوز و شبکه‌های ناپایدار گاهی یک‌بار جواب خالی می‌دهند؛ بدون تلاش دوباره، منبع قیمت یا
        // فید معتبر بی‌دلیل «خطادار» می‌شد (نتیجه‌ی خالی هر بار فقط با تأخیر کوتاه دوباره پرسیده می‌شود).
        $ips = [];
        for ($attempt = 1; $attempt <= self::DNS_ATTEMPTS && $ips === []; $attempt++) {
            foreach (@dns_get_record($host, DNS_A + DNS_AAAA) ?: [] as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($ip)) {
                    $ips[] = $ip;
                }
            }

            if ($ips === [] && $attempt < self::DNS_ATTEMPTS) {
                usleep(self::DNS_RETRY_MS * 1000);
            }
        }

        return array_values(array_unique($ips));
    }
}
