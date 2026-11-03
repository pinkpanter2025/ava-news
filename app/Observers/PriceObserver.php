<?php

namespace App\Observers;

use App\Models\PriceItem;
use App\Services\Cache\SiteCache;
use Illuminate\Database\Eloquent\Model;

/**
 * پاک‌کردن کش سایت (نوار و جدول قیمت) هنگام تغییر قلم یا ثبت قیمت.
 * ترتیب قلم تازه هم اینجا تعیین می‌شود: انتهای فهرست، تا دبیر مجبور به وارد کردن شماره نباشد.
 */
class PriceObserver
{
    public function __construct(private readonly SiteCache $cache) {}

    public function creating(Model $model): void
    {
        if ($model instanceof PriceItem && (int) $model->sort_order <= 0) {
            $model->sort_order = ((int) PriceItem::query()->max('sort_order')) + 1;
        }
    }

    /** حذف قلمی که قیمت ثبت‌شده دارد در لایه مدل هم رد می‌شود، چون تاریخچه‌اش cascade پاک می‌شد (false = لغو عملیات) */
    public function deleting(Model $model): ?bool
    {
        if ($model instanceof PriceItem && $model->history()->exists()) {
            return false;
        }

        return null;
    }

    public function saved(Model $model): void
    {
        $this->cache->forgetPrices();
    }

    public function deleted(Model $model): void
    {
        $this->cache->forgetPrices();
    }
}
