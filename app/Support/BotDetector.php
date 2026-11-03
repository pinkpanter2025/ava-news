<?php

namespace App\Support;

/**
 * تشخیص ساده‌ی ربات از روی User-Agent تا بازدید ربات‌ها در آمار خبر نیاید.
 * چرا ساده: هدف حذف ربات‌های معمول موتور جستجو، پیش‌نمایش لینک و ابزارهای خط فرمان است، نه مقابله با ربات مخرب
 * (برای آن‌ها سقف درخواست و کپچا داریم). User-Agent خالی هم ربات حساب می‌شود.
 */
final class BotDetector
{
    private const PATTERN = '/bot|crawl|spider|slurp|curl|wget|python|java\/|go-http|httpclient|headless|phantom|lighthouse|pingdom|uptime|monitor|facebookexternalhit|whatsapp|telegram|preview|fetch|scrapy|axios|node-fetch/i';

    public static function isBot(?string $userAgent): bool
    {
        $userAgent = trim((string) $userAgent);

        return $userAgent === '' || preg_match(self::PATTERN, $userAgent) === 1;
    }
}
