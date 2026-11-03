<?php

namespace App\Observers;

use App\Services\Cache\SiteCache;

/**
 * پاک‌کردن نقشه‌ی کش‌شده‌ی ریدایرکت‌ها با هر ساخت، ویرایش یا حذف.
 * شمارش بازدید (hits) با increment انجام می‌شود که رویداد مدل نمی‌زند، پس کش را بی‌دلیل پاک نمی‌کند.
 */
class RedirectObserver
{
    public function __construct(private readonly SiteCache $cache) {}

    public function saved(): void
    {
        $this->cache->forgetRedirects();
    }

    public function deleted(): void
    {
        $this->cache->forgetRedirects();
    }
}
