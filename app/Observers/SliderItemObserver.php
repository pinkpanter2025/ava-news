<?php

namespace App\Observers;

use App\Models\News;
use App\Models\SliderItem;
use App\Services\Cache\SiteCache;

/** کش اسلایدر سایت با هر افزودن، ویرایش (ترتیب/تاریخ) یا حذف اسلاید تازه می‌شود */
class SliderItemObserver
{
    public function __construct(private readonly SiteCache $cache) {}

    public function saved(SliderItem $item): void
    {
        $this->cache->forgetSlider();

        // تیک «نمایش در اسلایدر» خبر با وضعیت واقعی اسلاید هماهنگ بماند (روشن/خاموش از فرم خبر یا از صفحه اسلایدر)
        if ($item->wasRecentlyCreated || $item->wasChanged('active_until')) {
            News::query()->whereKey($item->news_id)->update(['show_in_slider' => ! $item->isExpired()]);
        }
    }

    public function deleted(SliderItem $item): void
    {
        $this->cache->forgetSlider();
    }
}
