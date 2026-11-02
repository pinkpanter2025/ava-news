<?php

namespace App\Observers;

use App\Models\Menu;
use App\Services\Cache\SiteCache;

/** پاک‌کردن کش منوها با هر تغییر خود منو (مثلاً عنوان) */
class MenuObserver
{
    public function __construct(private readonly SiteCache $cache) {}

    public function saved(Menu $menu): void
    {
        $this->cache->forgetMenus();
    }

    public function deleted(Menu $menu): void
    {
        $this->cache->forgetMenus();
    }
}
