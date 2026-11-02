<?php

namespace App\Services\Comments;

use App\Enums\CommentStatus;
use App\Models\Comment;
use Illuminate\Support\Facades\Cache;

/**
 * تعداد نظرهای منتظر تأیید برای نشان (badge) منوی پنل.
 * چرا کش: منو در هر صفحه رندر می‌شود و نباید هر بار COUNT بزند. با هر تغییر نظر (CommentObserver) پاک می‌شود،
 * پس عدد کهنه نمی‌ماند؛ TTL فقط پشتوانه است.
 */
final class PendingCommentsCounter
{
    public const CACHE_KEY = 'ava:admin:comments:pending-count';

    /** حداکثر عمر کش (ثانیه) */
    private const TTL = 300;

    public static function count(): int
    {
        return (int) Cache::remember(
            self::CACHE_KEY,
            self::TTL,
            fn (): int => Comment::query()->where('status', CommentStatus::Pending)->count(),
        );
    }

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
