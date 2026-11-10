<?php

namespace Database\Seeders;

use App\Models\SocialLink;
use App\Services\SettingService;
use App\Support\SocialIcons;
use Illuminate\Database\Seeder;

/**
 * انتقال چهار شبکه‌ی ثابت قبلی (کلیدهای social_* در تنظیمات) به جدول پویا.
 * firstOrCreate با کلید آیکون: اجرای دوباره چیزی را بازنویسی نمی‌کند و ویرایش مدیر حفظ می‌شود.
 */
class SocialLinkSeeder extends Seeder
{
    /** @var array<string, string> کلید آیکون ← کلید تنظیم قدیمی */
    private const LEGACY_SETTINGS = [
        'telegram' => 'social_telegram',
        'instagram' => 'social_instagram',
        'x' => 'social_x',
        'eitaa' => 'social_eitaa',
    ];

    public function run(): void
    {
        $settings = app(SettingService::class);
        $order = 0;

        foreach (self::LEGACY_SETTINGS as $icon => $settingKey) {
            $url = $settings->get($settingKey);
            $url = is_string($url) ? trim($url) : '';

            SocialLink::firstOrCreate(['icon' => $icon], [
                'name' => SocialIcons::PRESETS[$icon],
                'url' => $url !== '' ? $url : null,
                'sort_order' => ++$order,
                // شبکه‌ی بدون آدرس هم روشن است: در فوتر آیکون کم‌رنگ و غیرقابل کلیک دیده می‌شود تا مدیر آدرسش را وارد کند
                'is_active' => true,
            ]);
        }
    }
}
