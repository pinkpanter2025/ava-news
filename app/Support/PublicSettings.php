<?php

namespace App\Support;

use App\Services\SettingService;

/** فهرست سفید تنظیماتی که اجازه ارسال به مرورگر را دارند */
class PublicSettings
{
    /**
     * چرا فهرست سفید: هر کلید جدید (مثل ai_daily_budget_usd) به‌طور پیش‌فرض خصوصی می‌ماند
     * و فقط با اضافه کردن صریح به این فهرست عمومی می‌شود.
     *
     * @var list<string>
     */
    public const KEYS = [
        'site_name',
        'site_tagline',
        'footer_text',
        'social_telegram',
        'social_instagram',
        'social_x',
        'social_eitaa',
        'slider_count',
    ];

    /**
     * فقط تنظیمات عمومی (کلید => مقدار).
     *
     * @return array<string, mixed>
     */
    public static function from(SettingService $settings): array
    {
        return array_intersect_key($settings->all(), array_flip(self::KEYS));
    }
}
