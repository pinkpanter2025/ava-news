<?php

namespace App\Models;

use App\Services\Cache\PageCache;
use App\Services\Cache\SiteCache;
use App\Services\SettingService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * تنظیم سایت (کلید و مقدار)
 *
 * @property string $key
 * @property mixed $value
 */
#[Fillable(['key', 'value'])]
class Setting extends Model
{
    /**
     * هر تغییر باید کش را پاک کند تا مقدار تازه فوراً در سایت دیده شود.
     * رویدادها روی خود مدل‌اند؛ پس update/delete گروهی بدون مدل کش را پاک نمی‌کنند.
     */
    protected static function booted(): void
    {
        static::saved(function (Setting $setting): void {
            SettingService::flush();
            // نام سایت، لوگو و مانند آن در همه‌ی صفحه‌هاست
            PageCache::flush();
            // تنظیم‌هایی مثل slider_count و breaking_hours خروجی عمومی را عوض می‌کنند؛ کش سایت هم تازه شود
            app(SiteCache::class)->forgetForSetting($setting->key);
        });
        static::deleted(function (Setting $setting): void {
            SettingService::flush();
            PageCache::flush();
            app(SiteCache::class)->forgetForSetting($setting->key);
        });
    }

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'value' => 'array',
        ];
    }
}
