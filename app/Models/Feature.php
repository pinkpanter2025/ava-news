<?php

namespace App\Models;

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
        static::saved(fn () => FeatureService::flush());
        static::deleted(fn () => FeatureService::flush());
    }

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
        ];
    }
}
