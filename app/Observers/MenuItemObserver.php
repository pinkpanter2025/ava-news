<?php

namespace App\Observers;

use App\Models\MenuItem;
use App\Services\Cache\SiteCache;

/**
 * قفل حذف آیتم دارای زیرآیتم و پاک‌کردن کش منوها.
 * چرا قفل در مدل: کلید خارجی parent_id در دیتابیس nullOnDelete است و حذف والد، زیرآیتم‌ها را بی‌صدا به آیتم سطح اول تبدیل می‌کرد.
 */
class MenuItemObserver
{
    public function __construct(private readonly SiteCache $cache) {}

    /** false = لغو حذف */
    public function deleting(MenuItem $item): ?bool
    {
        return $item->deletionBlockReason() === null ? null : false;
    }

    public function saved(MenuItem $item): void
    {
        $this->cache->forgetMenus();
    }

    public function deleted(MenuItem $item): void
    {
        $this->cache->forgetMenus();
    }
}
