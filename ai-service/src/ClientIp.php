<?php

declare(strict_types=1);

namespace AvaAi;

/**
 * IP واقعی درخواست‌کننده پشت proxy و فهرست IP مجاز.
 *
 * چرا: پشت Nginx/بالانسر، REMOTE_ADDR همیشه IP خود proxy است؛ سقف درخواست همه را یکی می‌دید و فهرست مجاز بی‌اثر بود.
 * هدر IP فقط وقتی پذیرفته می‌شود که درخواست واقعاً از یکی از proxyهای TRUSTED_PROXIES آمده باشد؛ وگرنه هر کسی
 * می‌توانست با هدر جعلی X-Forwarded-For هم سقف درخواست را دور بزند و هم خود را IP مجاز جا بزند.
 */
final class ClientIp
{
    /**
     * @param  array<string, string>  $headers  نام هدرها با حروف کوچک (مثل x-forwarded-for)
     */
    public static function resolve(string $remoteAddr, array $headers, Config $config): string
    {
        $trusted = self::list($config->get('TRUSTED_PROXIES'));
        if ($trusted === [] || ! in_array($remoteAddr, $trusted, true)) {
            return $remoteAddr;
        }

        $header = strtolower($config->get('CLIENT_IP_HEADER', 'X-Forwarded-For'));
        $chain = array_values(array_filter(array_map('trim', explode(',', $headers[$header] ?? ''))));

        // از راست به چپ: اولین IP که خودش proxy مورد اعتماد نیست، IP واقعی است (چپ‌ترین را خود کاربر می‌تواند بسازد)
        foreach (array_reverse($chain) as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_IP) !== false && ! in_array($candidate, $trusted, true)) {
                return $candidate;
            }
        }

        return $remoteAddr;
    }

    /** خالی = همه مجاز (پیش‌فرض)؛ وگرنه فقط IPهای فهرست ALLOWED_IPS */
    public static function isAllowed(string $ip, Config $config): bool
    {
        $allowed = self::list($config->get('ALLOWED_IPS'));

        return $allowed === [] || in_array($ip, $allowed, true);
    }

    /** @return list<string> */
    private static function list(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }
}
