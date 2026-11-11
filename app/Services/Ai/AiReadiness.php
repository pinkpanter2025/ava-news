<?php

namespace App\Services\Ai;

use App\Filament\Pages\AiSettings;
use App\Services\Ai\Service\AiServiceClient;
use App\Services\Ai\Service\AiServiceException;
use Illuminate\Support\Facades\Cache;

/**
 * آیا ارائه‌دهنده‌ی «واقعی» با کلید ثبت‌شده آماده است؟
 *
 * قانون پروژه: تا وقتی ارائه‌دهنده‌ی واقعی (نه fake) با کلید تنظیم نشده، خط تولید RSS خبر را بازنویسی نمی‌کند و فقط
 * «متن خام منبع – نیاز به بازنویسی» (غیرقابل انتشار) می‌سازد. fake فقط برای «آزمایش روی یک خبر نمونه» و تست‌هاست.
 * نتیجه یک دقیقه در کش می‌ماند تا خط تولید (هر دقیقه) به سرویس فشار نیاورد؛ ذخیره‌ی کلید یا ارائه‌دهنده در پنل آن را فوراً پاک می‌کند.
 */
class AiReadiness
{
    private const CACHE_KEY = 'ava:ai:real-provider-ready';

    /** پیام فارسی هشدار برای «تنظیمات هوش مصنوعی» و داشبورد */
    public const WARNING = 'بازنویسی خودکار تا ثبت کلید هوش مصنوعی متوقف است؛ خبرهای RSS به‌صورت متن خام و غیرقابل انتشار ذخیره می‌شوند.';

    public function __construct(private readonly AiServiceClient $client) {}

    public function realProviderReady(): bool
    {
        return (bool) Cache::remember(self::CACHE_KEY, 60, fn (): bool => $this->check());
    }

    /** پیام هشدار اگر آماده نیست، وگرنه null */
    public function warning(): ?string
    {
        return $this->realProviderReady() ? null : self::WARNING;
    }

    /**
     * هشدار بدون هیچ درخواست شبکه (برای داشبورد): ارائه‌دهنده fake یا سرویس تنظیم‌نشده قطعی است؛
     * وگرنه فقط نتیجه‌ی کش‌شده‌ی بررسی کلید خوانده می‌شود و اگر هنوز بررسی نشده، هشدار نمی‌دهد.
     */
    public function warningWithoutNetwork(): ?string
    {
        if (AiSettings::activeProvider() === 'fake' || ! $this->client->isConfigured()) {
            return self::WARNING;
        }

        return Cache::get(self::CACHE_KEY) === false ? self::WARNING : null;
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function check(): bool
    {
        $provider = AiSettings::activeProvider();

        if ($provider === 'fake' || ! $this->client->isConfigured()) {
            return false;
        }

        try {
            return (bool) ($this->client->keys()['providers'][$provider]['configured'] ?? false);
        } catch (AiServiceException) {
            // سرویس در دسترس نیست: بازنویسی ممکن نیست؛ خبر خام ساخته می‌شود تا کار نماند
            return false;
        }
    }
}
