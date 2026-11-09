<?php

namespace App\Models;

use App\Services\Cache\PageCache;
use App\Services\Cache\SiteCache;
use App\Services\FeatureService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** ویژگی قابل روشن و خاموش سایت */
#[Fillable(['key', 'title', 'is_enabled'])]
class Feature extends Model
{
    /**
     * هر تغییر باید کش را پاک کند تا مدیر بعد از خاموش/روشن کردن، فوراً اثر را ببیند.
     * رویدادها روی خود مدل‌اند؛ پس update/delete گروهی بدون مدل کش را پاک نمی‌کنند.
     */
    protected static function booted(): void
    {
        static::saved(function (Feature $feature): void {
            FeatureService::flush();
            PageCache::flush();
            app(SiteCache::class)->forgetForFeature($feature->key);
        });
        static::deleted(function (Feature $feature): void {
            FeatureService::flush();
            PageCache::flush();
            app(SiteCache::class)->forgetForFeature($feature->key);
        });
    }

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
        ];
    }
}
