<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/** خواندن و نوشتن تنظیمات سایت با یک کوئری و کش دائمی */
class SettingService
{
    /** کلید ثابت کش؛ مدل Setting هنگام تغییر همین کلید را پاک می‌کند */
    public const CACHE_KEY = 'ava:settings';

    /** مقدار تنظیم را با همان ساختار ذخیره‌شده (مثلاً آرایه fa/en) برمی‌گرداند */
    public function get(string $key, mixed $default = null): mixed
    {
        $settings = $this->all();

        return array_key_exists($key, $settings) ? $settings[$key] : $default;
    }

    /** ذخیره تنظیم؛ پاک شدن کش از طریق رویداد saved مدل انجام می‌شود */
    public function set(string $key, mixed $value): void
    {
        Setting::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    /**
     * همه تنظیمات (کلید => مقدار).
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        /** @var array<string, mixed> */
        return Cache::rememberForever(
            self::CACHE_KEY,
            fn (): array => Setting::query()->pluck('value', 'key')->all(),
        );
    }

    /** پاک کردن کش (فقط توسط رویدادهای مدل فراخوانی می‌شود) */
    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
