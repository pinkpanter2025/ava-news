<?php

namespace App\Observers;

use App\Models\Comment;
use App\Services\Cache\SiteCache;
use App\Services\Comments\PendingCommentsCounter;

/**
 * پاک‌کردن کش‌های وابسته به نظر: شمارنده‌ی منتظر تأیید پنل و کش صفحه‌ی همان خبر در سایت.
 * چرا observer: نظر از چند مسیر عوض می‌شود (دکمه‌های پنل، عملیات گروهی، فرم سایت، پاسخ رسمی) و همه باید یکسان رفتار کنند.
 */
class CommentObserver
{
    public function __construct(private readonly SiteCache $cache) {}

    public function saved(Comment $comment): void
    {
        $this->flush($comment);
    }

    public function deleted(Comment $comment): void
    {
        $this->flush($comment);
    }

    public function restored(Comment $comment): void
    {
        $this->flush($comment);
    }

    public function forceDeleted(Comment $comment): void
    {
        $this->flush($comment);
    }

    private function flush(Comment $comment): void
    {
        PendingCommentsCounter::flush();
        $this->cache->forgetNews($comment->news_id);
    }
}
