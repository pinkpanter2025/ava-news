<?php

namespace App\Services;

use App\Models\Feature;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** خواندن وضعیت ویژگی‌های سایت (روشن/خاموش) با یک کوئری و کش دائمی */
class FeatureService
{
    /** کلید ثابت کش؛ مدل Feature هنگام تغییر همین کلید را پاک می‌کند */
    public const CACHE_KEY = 'ava:features';

    /**
     * کلیدهای ناموجودی که قبلاً هشدارشان ثبت شده.
     * چرا: سرویس singleton است و بدون این حافظه، هر درخواست برای همان کلید لاگ تکراری می‌ساخت.
     *
     * @var array<string, true>
     */
    private array $warnedKeys = [];

    /** آیا ویژگی روشن است؟ کلید ناموجود یعنی خاموش (ایمن‌ترین حالت پیش‌فرض) */
    public function isEnabled(string $key): bool
    {
        $features = $this->all();

        if (! array_key_exists($key, $features)) {
            $this->warnOnce($key);

            return false;
        }

        return $features[$key];
    }

    /**
     * وضعیت همه ویژگی‌ها (کلید => روشن/خاموش).
     *
     * @return array<string, bool>
     */
    public function all(): array
    {
        /** @var array<string, bool> */
        return Cache::rememberForever(
            self::CACHE_KEY,
            fn (): array => Feature::query()->pluck('is_enabled', 'key')->map(fn ($v): bool => (bool) $v)->all(),
        );
    }

    /** پاک کردن کش (فقط توسط رویدادهای مدل فراخوانی می‌شود) */
    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function warnOnce(string $key): void
    {
        if (isset($this->warnedKeys[$key])) {
            return;
        }

        $this->warnedKeys[$key] = true;
        Log::warning("Feature flag [{$key}] does not exist; treated as disabled.");
    }
}
