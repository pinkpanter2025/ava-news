<?php

namespace App\Support;

use App\Services\SettingService;
use App\Services\Social\SocialLinkService;
use Illuminate\Support\Facades\Cache;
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
     * ابعاد فایل لوگو (مسیر روی دیسک public)؛ برای SVG از width/height یا viewBox. کش دائمی به ازای هر مسیر
     * (فایل لوگو عوض شود مسیر هم عوض می‌شود، پس کلید کهنه نمی‌ماند).
     *
     * @return array{width: int, height: int}|null
     */
    private static function imageSize(string $path): ?array
    {
        /** @var array{width: int, height: int}|false $size */
        $size = Cache::rememberForever('ava:image-size:'.md5($path), function () use ($path): array|false {
            $disk = Storage::disk('public');
            if (! $disk->exists($path)) {
                return false;
            }

            if (str_ends_with(strtolower($path), '.svg')) {
                $svg = (string) $disk->get($path);
                if (preg_match('/viewBox\s*=\s*["\']\s*[-\d.]+[\s,]+[-\d.]+[\s,]+([\d.]+)[\s,]+([\d.]+)/i', $svg, $match) === 1 && (float) $match[1] > 0 && (float) $match[2] > 0) {
                    return ['width' => (int) round((float) $match[1]), 'height' => (int) round((float) $match[2])];
                }

                return false;
            }

            $info = @getimagesizefromstring((string) $disk->get($path));

            return $info === false ? false : ['width' => (int) $info[0], 'height' => (int) $info[1]];
        });

        return $size === false ? null : $size;
    }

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
        // ابعاد لوگو برای width/height تصویر (جلوگیری از جابه‌جایی صفحه)
        foreach (['logo_light', 'logo_dark'] as $key) {
            $path = $settings->get($key);
            $public[$key.'_size'] = is_string($path) && $path !== '' ? self::imageSize($path) : null;
        }

        // شبکه‌های اجتماعی پویا (فقط فعال‌ها، با آدرس عمومی آیکون سفارشی)
        $public['social_links'] = app(SocialLinkService::class)->publicList();

        return $public;
    }
}
