<?php

namespace App\Support;

use App\Services\SettingService;
use App\Services\Social\SocialLinkService;
use Illuminate\Support\Facades\Storage;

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
        'slider_count',
        'short_intro',
        'contact_email',
        'contact_phone',
        'contact_address',
        'logo_light',
        'logo_dark',
        'favicon',
    ];

    /**
     * کلیدهایی که در تنظیمات «مسیر فایل» هستند و به مرورگر «آدرس عمومی» داده می‌شوند.
     *
     * @var list<string>
     */
    public const FILE_KEYS = ['logo_light', 'logo_dark', 'favicon'];

    /**
     * فقط تنظیمات عمومی (کلید => مقدار).
     *
     * @return array<string, mixed>
     */
    public static function from(SettingService $settings): array
    {
        $public = array_intersect_key($settings->all(), array_flip(self::KEYS));

        foreach (self::FILE_KEYS as $key) {
            $path = $public[$key] ?? null;
            // مسیر خام دیسک به مرورگر نمی‌رود؛ آدرس عمومی یا رشته‌ی خالی
            $public[$key] = is_string($path) && $path !== '' ? Storage::disk('public')->url($path) : '';
        }

        // شبکه‌های اجتماعی پویا (فقط فعال‌ها، با آدرس عمومی آیکون سفارشی)
        $public['social_links'] = app(SocialLinkService::class)->publicList();

        return $public;
    }
}
