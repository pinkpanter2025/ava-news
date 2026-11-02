<?php

namespace App\Services\Contact;

use App\Models\ContactMessage;
use Illuminate\Support\Facades\Cache;

/**
 * تعداد پیام‌های تماس خوانده‌نشده برای نشان (badge) منوی پنل (کش کوتاه؛ با هر تغییر پیام پاک می‌شود).
 */
final class UnreadContactMessagesCounter
{
    public const CACHE_KEY = 'ava:admin:contact:unread-count';

    private const TTL = 300;

    public static function count(): int
    {
        return (int) Cache::remember(
            self::CACHE_KEY,
            self::TTL,
            fn (): int => ContactMessage::query()->where('is_read', false)->count(),
        );
    }

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
