<?php

namespace App\Observers;

use App\Models\SliderItem;
use App\Services\Cache\SiteCache;

/** کش اسلایدر سایت با هر افزودن، ویرایش (ترتیب/تاریخ) یا حذف اسلاید تازه می‌شود */
class SliderItemObserver
{
    public function __construct(private readonly SiteCache $cache) {}

    public function saved(SliderItem $item): void
    {
        $this->cache->forgetSlider();
    }

    public function deleted(SliderItem $item): void
    {
        $this->cache->forgetSlider();
    }
}
