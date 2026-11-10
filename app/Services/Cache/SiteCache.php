<?php

namespace App\Services\Cache;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * کش سایت عمومی با «کلید نسخه» (version key).
 *
 * چرا کلید نسخه و نه tags: درایور database (محیط توسعه) از tags پشتیبانی نمی‌کند، ولی Redis سرور اصلی می‌کند؛
 * یک روش که روی هر دو یکسان کار کند از اختلاف رفتار توسعه و سرور جلوگیری می‌کند.
 * هر گروه (categories، slider، breaking، tags، news) یک نسخه دارد و کلید داده‌ها شامل نسخه است؛
 * «پاک کردن» یعنی عوض کردن نسخه: داده‌ی قدیمی بی‌دردسر بی‌استفاده می‌شود و با TTL خودش از بین می‌رود.
 * سایت عمومی (فاز ۴) فقط از remember() استفاده می‌کند و هر تغییر مدل/تنظیمات forget*() مربوط را صدا می‌زند.
 */
class SiteCache
{
    public const GROUP_CATEGORIES = 'categories';

    public const GROUP_SLIDER = 'slider';

    public const GROUP_BREAKING = 'breaking';

    public const GROUP_TAGS = 'tags';

    public const GROUP_NEWS = 'news';

    public const GROUP_MENUS = 'menus';

    public const GROUP_PAGES = 'pages';

    public const GROUP_ADS = 'ads';

    public const GROUP_PRICES = 'prices';

    public const GROUP_REDIRECTS = 'redirects';

    /** پیشوند همه کلیدهای کش سایت */
    private const PREFIX = 'ava:site:';

    /** @var list<string> گروه‌های ثابت؛ گروه‌های «news.{id}» پویا هستند */
    public const GROUPS = [
        self::GROUP_CATEGORIES,
        self::GROUP_SLIDER,
        self::GROUP_BREAKING,
        self::GROUP_TAGS,
        self::GROUP_NEWS,
        self::GROUP_MENUS,
        self::GROUP_PAGES,
        self::GROUP_ADS,
        self::GROUP_PRICES,
        self::GROUP_REDIRECTS,
    ];

    /** @var array<string, string> نسخه‌های خوانده‌شده در همین درخواست (سرویس scoped است؛ بین درخواست‌ها نمی‌ماند) */
    private array $versions = [];

    /** نسخه فعلی یک گروه (اگر هنوز نباشد ساخته می‌شود)؛ در هر درخواست یک بار از کش خوانده می‌شود */
    public function version(string $group): string
    {
        /** @var string */
        return $this->versions[$group] ??= Cache::rememberForever($this->versionKey($group), fn (): string => $this->newToken());
    }

    /** کلید کامل داده‌ی یک گروه، شامل نسخه فعلی */
    public function key(string $group, string $name): string
    {
        return self::PREFIX.$group.':'.$this->version($group).':'.$name;
    }

    /**
     * خواندن/ساخت داده‌ی کش‌شده‌ی یک گروه.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function remember(string $group, string $name, int $seconds, Closure $callback): mixed
    {
        return Cache::remember($this->key($group, $name), $seconds, $callback);
    }

    /** دسته‌ها (ساخت، ویرایش، حذف، ترتیب، فعال/غیرفعال) */
    public function forgetCategories(): void
    {
        $this->bump(self::GROUP_CATEGORIES);
    }

    /** اسلایدر (افزودن، ترتیب، حذف، تاریخ، تعداد نمایش) */
    public function forgetSlider(): void
    {
        $this->bump(self::GROUP_SLIDER);
    }

    /** خبرهای فوری (فوری شدن، تمدید، پایان، ساعت فوری) */
    public function forgetBreaking(): void
    {
        $this->bump(self::GROUP_BREAKING);
    }

    /** برچسب‌ها (ویرایش، حذف، ادغام)؛ فهرست خبرهای هر برچسب هم به همین دلیل باید تازه شود */
    public function forgetTags(): void
    {
        $this->bump(self::GROUP_TAGS);
        $this->bump(self::GROUP_NEWS);
    }

    /** اخبار؛ با شناسه، نسخه‌ی همان خبر هم عوض می‌شود (صفحه تکی خبر) */
    public function forgetNews(?int $id = null): void
    {
        $this->bump(self::GROUP_NEWS);

        if ($id !== null) {
            $this->bump(self::GROUP_NEWS.'.'.$id);
        }
    }

    /**
     * منوها (آیتم، ترتیب، فعال/غیرفعال، عنوان).
     * توجه: لینک آیتم دسته به نامک دسته بستگی دارد؛ کش منو در سایت عمومی باید نسخه‌ی گروه دسته‌ها را هم در کلید بگیرد.
     */
    public function forgetMenus(): void
    {
        $this->bump(self::GROUP_MENUS);
    }

    /** صفحات ثابت؛ نامک صفحه در آدرس آیتم‌های منو هم هست، پس منوها هم تازه می‌شوند */
    public function forgetPages(): void
    {
        $this->bump(self::GROUP_PAGES);
        $this->bump(self::GROUP_MENUS);
    }

    /** جایگاه‌های تبلیغاتی (تصویر، کد، لینک، تاریخ، فعال/غیرفعال) */
    public function forgetAds(): void
    {
        $this->bump(self::GROUP_ADS);
    }

    /** قیمت بازار (اقلام، ترتیب، نمایش در نوار و جدول، قیمت جدید) */
    public function forgetPrices(): void
    {
        $this->bump(self::GROUP_PRICES);
    }

    /** ریدایرکت‌ها (ساخت، ویرایش، حذف، تغییر نامک خبر)؛ middleware نقشه‌ی ریدایرکت را از همین گروه می‌خواند */
    public function forgetRedirects(): void
    {
        $this->bump(self::GROUP_REDIRECTS);
    }

    /** پاک کردن همه گروه‌های ثابت (مثلاً پس از تغییر بزرگ داده) */
    public function forgetAll(): void
    {
        foreach (self::GROUPS as $group) {
            $this->bump($group);
        }
    }

    /**
     * پاک کردن کش مربوط به یک تنظیم سایت؛ فقط تنظیم‌هایی که خروجی عمومی را تغییر می‌دهند.
     * چرا اینجا: تغییر slider_count و breaking_hours از طریق SettingService/Setting می‌گذرد و باید کش را تازه کند.
     */
    public function forgetForSetting(string $key): void
    {
        match ($key) {
            'slider_count' => $this->forgetSlider(),
            'breaking_hours' => $this->forgetBreaking(),
            default => null,
        };
    }

    /**
     * پاک کردن کش مربوط به یک ویژگی سایت؛ کلیدهایی که خروجی صفحه‌ها (هدر، خبر) را عوض می‌کنند: اعضا و زمان به‌روزرسانی خبر.
     */
    public function forgetForFeature(string $key): void
    {
        if (in_array($key, ['member_registration', 'member_login', 'news_updated_at'], true)) {
            $this->forgetMenus();
            $this->forgetNews();
        }
    }

    private function versionKey(string $group): string
    {
        return self::PREFIX.'version:'.$group;
    }

    /** نسخه تازه: توکن تصادفی تا دو تغییر هم‌زمان هرگز یک نسخه نسازند (شمارنده race دارد) */
    private function bump(string $group): void
    {
        $token = $this->newToken();
        Cache::forever($this->versionKey($group), $token);
        $this->versions[$group] = $token;
        // هر تغییر محتوا، صفحه‌های کش‌شده‌ی مهمان‌ها را هم بی‌اعتبار می‌کند
        PageCache::flush();
    }

    private function newToken(): string
    {
        return Str::lower(Str::random(12));
    }
}
