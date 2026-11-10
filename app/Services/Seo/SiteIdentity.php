<?php

namespace App\Services\Seo;

use App\Services\SettingService;
use App\Services\Social\SocialLinkService;
use Illuminate\Support\Facades\Storage;

/**
 * هویت سایت (نام، لوگو، شبکه‌ها) برای JSON-LD، فید و متا.
 * چرا جدا از PublicSettings: آن کلاس آدرس نسبی برای مرورگر می‌دهد، ولی داده‌ی ساختاریافته و فید آدرس کامل می‌خواهند.
 */
class SiteIdentity
{
    public function __construct(private readonly SettingService $settings, private readonly SocialLinkService $social) {}

    public function name(string $locale): string
    {
        return $this->localized('site_name', $locale) ?: ($locale === 'en' ? 'Ava News' : 'آوا نیوز');
    }

    public function tagline(string $locale): string
    {
        return $this->localized('site_tagline', $locale);
    }

    /** معرفی کوتاه سایت (توضیح صفحه‌ی اصلی) */
    public function shortIntro(string $locale): string
    {
        return $this->localized('short_intro', $locale) ?: $this->tagline($locale);
    }

    /** لوگوی روشن (برای ناشر در JSON-LD) یا null */
    public function logoUrl(): ?string
    {
        $path = $this->settings->get('logo_light');

        return is_string($path) && $path !== '' ? $this->absolute(Storage::disk('public')->url($path)) : null;
    }

    /** تصویر پیش‌فرض اشتراک‌گذاری؛ اگر مدیر نگذاشته باشد لوگو */
    public function defaultImageUrl(): ?string
    {
        $path = $this->settings->get('seo_default_image');

        return is_string($path) && $path !== '' ? $this->absolute(Storage::disk('public')->url($path)) : $this->logoUrl();
    }

    /** @return list<string> آدرس شبکه‌های دارای لینک (برای sameAs)؛ آیکون بدون لینک اینجا نمی‌آید */
    public function socialUrls(): array
    {
        return array_values(array_filter(array_map(fn (array $link): ?string => $link['url'], $this->social->publicList())));
    }

    /** آدرس نسبی را به آدرس کامل سایت تبدیل می‌کند */
    public function absolute(string $url): string
    {
        return str_starts_with($url, 'http://') || str_starts_with($url, 'https://') ? $url : url($url);
    }

    private function localized(string $key, string $locale): string
    {
        $value = $this->settings->get($key);
        if (! is_array($value)) {
            return is_string($value) ? $value : '';
        }

        return (string) ($value[$locale] ?? '') ?: (string) ($value['fa'] ?? '');
    }
}
