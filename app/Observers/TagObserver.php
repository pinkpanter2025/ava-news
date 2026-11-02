<?php

namespace App\Observers;

use App\Models\Tag;
use App\Services\Cache\SiteCache;

/**
 * پاک‌کردن کش سایت هنگام ویرایش یا حذف برچسب.
 * ادغام برچسب‌ها pivot را با کوئری مستقیم جابه‌جا می‌کند (بدون رویداد مدل)، پس سرویس ادغام خودش هم forgetTags صدا می‌زند.
 */
class TagObserver
{
    public function __construct(private readonly SiteCache $cache) {}

    /** حذف برچسب دارای خبر در لایه مدل هم رد می‌شود (false = لغو عملیات) */
    public function deleting(Tag $tag): ?bool
    {
        return $tag->deletionBlockReason() === null ? null : false;
    }

    public function saved(Tag $tag): void
    {
        $this->cache->forgetTags();
    }

    public function deleted(Tag $tag): void
    {
        $this->cache->forgetTags();
    }
}
