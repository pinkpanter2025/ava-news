<?php

namespace App\Observers;

use App\Models\Page;
use App\Services\Cache\SiteCache;

/** پاک‌کردن کش صفحات (و منوها، چون آدرس آیتم‌های منو به نامک صفحه بستگی دارد) با هر تغییر صفحه */
class PageObserver
{
    public function __construct(private readonly SiteCache $cache) {}

    public function saved(Page $page): void
    {
        $this->cache->forgetPages();
    }

    public function deleted(Page $page): void
    {
        $this->cache->forgetPages();
    }

    public function restored(Page $page): void
    {
        $this->cache->forgetPages();
    }

    public function forceDeleted(Page $page): void
    {
        $this->cache->forgetPages();
    }
}
