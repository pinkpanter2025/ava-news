<?php

namespace App\Services\Cache;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * کش کامل صفحه برای مهمان‌ها (کلید نسخه + محتوای پاسخ).
 *
 * چرا یک «نسخه‌ی سراسری»: هر تغییری که صفحه‌ای را عوض می‌کند (انتشار یا ویرایش خبر، دسته، منو، تبلیغ، قیمت، تنظیمات، ویژگی‌ها)
 * پیش‌تر از SiteCache::bump() یا رویداد مدل Setting/Feature می‌گذرد؛ همان نقطه‌ها نسخه‌ی صفحه‌ها را عوض می‌کنند
 * و همه‌ی صفحه‌های کش‌شده یک‌جا بی‌اعتبار می‌شوند، بی‌آنکه لازم باشد بدانیم هر تغییر کدام صفحه را می‌سازد.
 * نسخه‌ی قدیمی با TTL خودش از بین می‌رود (Redis/دیتابیس).
 */
class PageCache
{
    /** کلید نسخه‌ی سراسری صفحه‌ها */
    private const VERSION_KEY = 'ava:pagecache:version';

    /** صفت درخواست: صفحه‌ای که برای هر بازدیدکننده فرق می‌کند (مثل وضعیت رأی نظرسنجی) کش نشود */
    public const SKIP_ATTRIBUTE = 'page_cache.skip';

    public const TTL = 600;

    public static function version(): string
    {
        /** @var string */
        return Cache::rememberForever(self::VERSION_KEY, fn (): string => Str::lower(Str::random(12)));
    }

    /** همه‌ی صفحه‌های کش‌شده بی‌اعتبار می‌شوند */
    public static function flush(): void
    {
        Cache::forever(self::VERSION_KEY, Str::lower(Str::random(12)));
    }

    /** این درخواست را کش نکن (داده‌ی مخصوص بازدیدکننده در صفحه هست) */
    public static function skip(?Request $request = null): void
    {
        ($request ?? request())->attributes->set(self::SKIP_ATTRIBUTE, true);
    }
}
