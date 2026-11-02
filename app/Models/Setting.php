<?php

namespace App\Models;

use App\Services\SettingService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** تنظیم سایت (کلید و مقدار) */
#[Fillable(['key', 'value'])]
class Setting extends Model
{
    /**
     * هر تغییر باید کش را پاک کند تا مقدار تازه فوراً در سایت دیده شود.
     * رویدادها روی خود مدل‌اند؛ پس update/delete گروهی بدون مدل کش را پاک نمی‌کنند.
     */
    protected static function booted(): void
    {
        static::saved(fn () => SettingService::flush());
        static::deleted(fn () => SettingService::flush());
    }

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'value' => 'array',
        ];
    }
}
