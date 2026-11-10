<?php

namespace App\Services\Import\OldSite;

use Illuminate\Support\Facades\Cache;

/**
 * مؤدبانه بودن با سایت قبلی: حداکثر ۱ درخواست در ثانیه برای همه‌ی workerها (قفل مشترک در کش)،
 * و قطع‌کننده‌ی مدار: اگر خطاهای پشت‌سرهم (۴۲۹، ۵xx، قطع اتصال) زیاد شد، چند دقیقه هیچ درخواستی نمی‌رود.
 */
class OldSiteThrottle
{
    private const NEXT_KEY = 'ava:old-site:next-at';

    private const FAILURES_KEY = 'ava:old-site:failures';

    private const HALT_KEY = 'ava:old-site:halted-until';

    /** صبر می‌کند تا فاصله‌ی حداقل از درخواست قبلی (هر worker) گذشته باشد */
    public function wait(): void
    {
        $interval = max(0, (int) config('ava-import.old_site.interval_ms')) / 1000;
        if ($interval <= 0) {
            return;
        }

        Cache::lock('ava:old-site:throttle', 15)->block(15, function () use ($interval): void {
            $next = (float) Cache::get(self::NEXT_KEY, 0);
            $now = microtime(true);
            if ($next > $now) {
                usleep((int) (($next - $now) * 1_000_000));
            }
            Cache::put(self::NEXT_KEY, microtime(true) + $interval, 120);
        });
    }

    /** @return int ثانیه‌ی باقی‌مانده از توقف خودکار؛ ۰ یعنی مجاز است */
    public function haltedSeconds(): int
    {
        return max(0, (int) Cache::get(self::HALT_KEY, 0) - time());
    }

    public function success(): void
    {
        Cache::forget(self::FAILURES_KEY);
    }

    /** @return bool true اگر همین خطا باعث توقف خودکار شد */
    public function failure(): bool
    {
        $count = (int) Cache::get(self::FAILURES_KEY, 0) + 1;
        Cache::put(self::FAILURES_KEY, $count, 3600);

        if ($count >= (int) config('ava-import.old_site.halt_after_failures')) {
            Cache::put(self::HALT_KEY, time() + ((int) config('ava-import.old_site.halt_minutes')) * 60, 3600);
            Cache::forget(self::FAILURES_KEY);

            return true;
        }

        return false;
    }

    /**
     * ترجمه‌ی DNS میزبان سایت قبلی با کش ۱۰ دقیقه‌ای (چند worker هم‌زمان DNS ویندوز را زیر بار می‌بردند و ترجمه گاهی خالی برمی‌گشت).
     * نتیجه همچنان از UrlGuard می‌گذرد: IP داخلی یا خصوصی رد می‌شود.
     *
     * @return list<string>
     */
    public function resolve(string $host): array
    {
        /** @var list<string> $cached */
        $cached = Cache::get('ava:old-site:dns:'.$host, []);
        if ($cached !== []) {
            return $cached;
        }

        $ips = [];
        for ($attempt = 1; $attempt <= 3 && $ips === []; $attempt++) {
            foreach (@dns_get_record($host, DNS_A + DNS_AAAA) ?: [] as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                is_string($ip) && $ips[] = $ip;
            }
            $ips === [] && $attempt < 3 && usleep(300_000);
        }

        $ips = array_values(array_unique($ips));
        $ips !== [] && Cache::put('ava:old-site:dns:'.$host, $ips, 600);

        return $ips;
    }

    public function reset(): void
    {
        Cache::forget(self::FAILURES_KEY);
        Cache::forget(self::HALT_KEY);
        Cache::forget(self::NEXT_KEY);
    }
}
