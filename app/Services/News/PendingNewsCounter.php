<?php

namespace App\Services\News;

use App\Enums\NewsStatus;
use App\Models\News;
use Illuminate\Support\Facades\Cache;

/**
 * تعداد خبرهای منتظر تأیید برای نشان (badge) منوی پنل.
 * چرا کش: منو در هر صفحه رندر می‌شود و نباید هر بار COUNT بزند. با هر تغییر خبر (observer) کش پاک می‌شود،
 * پس عدد کهنه نمی‌ماند.
 */
final class PendingNewsCounter
{
    public const CACHE_KEY = 'ava:admin:news:pending-count';

    /** حداکثر عمر کش (ثانیه)؛ پشتوانه‌ای اگر پاک‌سازی به هر دلیل اجرا نشد */
    private const TTL = 300;

    public static function count(): int
    {
        return (int) Cache::remember(
            self::CACHE_KEY,
            self::TTL,
            fn (): int => News::query()->where('status', NewsStatus::Pending)->count(),
        );
    }

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
