<?php

namespace App\Support;

/**
 * فهرست گروه‌بندی‌شده‌ی ویژگی‌های سایت برای صفحه‌ی «مدیریت ویژگی‌ها».
 * کلیدها همان کلیدهای FeatureSeeder هستند؛ کلیدی که اینجا نباشد در گروه «عمومی» می‌آید تا هیچ ویژگی‌ای گم نشود.
 */
final class FeatureCatalog
{
    public const HEADER = 'header';

    public const HOME = 'home';

    public const ARTICLE = 'article';

    public const GENERAL = 'general';

    public const MEMBERS = 'members';

    public const AUTOMATION = 'automation';

    public const SEO = 'seo';

    /** @var array<string, string> عنوان فارسی گروه‌ها به ترتیب نمایش */
    public const GROUPS = [
        self::HEADER => 'هدر',
        self::HOME => 'صفحه اصلی',
        self::ARTICLE => 'صفحه خبر',
        self::MEMBERS => 'اعضا',
        self::AUTOMATION => 'خودکارسازی',
        self::SEO => 'سئو و سرعت',
        self::GENERAL => 'عمومی',
    ];

    /** @var array<string, array{0: string, 1: string}> کلید ← [گروه، توضیح کوتاه] */
    private const META = [
        'breaking_ticker' => [self::HEADER, 'نوار خبرهای فوری بالای سایت'],
        'price_ticker' => [self::HEADER, 'نوار قیمت ارز، سکه و طلا زیر هدر'],
        'language_switch' => [self::HEADER, 'دکمه‌ی تغییر زبان فارسی و انگلیسی'],
        'dark_mode' => [self::HEADER, 'دکمه‌ی حالت تیره و روشن'],

        'home_slider' => [self::HOME, 'اسلایدر خبرهای برگزیده'],
        'most_viewed' => [self::HOME, 'فهرست پربازدیدترین خبرها'],
        'hottest_news' => [self::HOME, 'فهرست داغ‌ترین خبرها'],
        'polls' => [self::HOME, 'نظرسنجی روز'],
        'newsletter' => [self::HOME, 'فرم عضویت در خبرنامه'],

        'show_author' => [self::ARTICLE, 'نام نویسنده زیر عنوان خبر'],
        'show_views' => [self::ARTICLE, 'تعداد بازدید خبر'],
        'show_date' => [self::ARTICLE, 'تاریخ انتشار خبر'],
        'last_updated' => [self::ARTICLE, 'زمان آخرین به‌روزرسانی سایت (هدر)'],
        'news_updated_at' => [self::ARTICLE, 'نمایش «به‌روزرسانی: …» کنار تاریخ انتشار خبر (فقط بعد از ویرایش محتوایی)'],
        'reading_time' => [self::ARTICLE, 'زمان تخمینی مطالعه'],
        'font_resize' => [self::ARTICLE, 'دکمه‌های کوچک و بزرگ کردن قلم'],
        'print_version' => [self::ARTICLE, 'دکمه‌ی نسخه‌ی چاپی'],
        'short_link' => [self::ARTICLE, 'لینک کوتاه برای اشتراک‌گذاری'],
        'share_buttons' => [self::ARTICLE, 'دکمه‌های اشتراک‌گذاری در شبکه‌ها'],
        'related_news' => [self::ARTICLE, 'خبرهای مرتبط پایین خبر'],
        'comments' => [self::ARTICLE, 'بخش نظرات کاربران'],

        'member_registration' => [self::MEMBERS, 'ثبت‌نام اعضای تازه (خاموش بودن ورود، ثبت‌نام را هم می‌بندد)'],
        'member_login' => [self::MEMBERS, 'ورود اعضا، پروفایل، ذخیره‌ها و ذخیره‌ی خبر (ورود پنل مدیریت جداست)'],

        'auto_prices' => [self::AUTOMATION, 'دریافت خودکار قیمت از منابع تعریف‌شده'],
        'auto_rss' => [self::AUTOMATION, 'دریافت زمان‌بندی‌شده‌ی فیدهای RSS'],
        'ai_pipeline' => [self::AUTOMATION, 'تبدیل خبر خام به پیش‌نویس با هوش مصنوعی (هرگز منتشر نمی‌کند)'],
        'daily_digest' => [self::AUTOMATION, 'ارسال خلاصه‌ی روزانه‌ی خبرنامه'],

        'price_table_economy' => [self::GENERAL, 'جدول قیمت‌ها در صفحه‌ی اقتصاد'],
        'social_links' => [self::GENERAL, 'لینک شبکه‌های اجتماعی سایت'],
        'ads' => [self::GENERAL, 'نمایش تبلیغات'],

        'structured_data' => [self::SEO, 'داده ساختاریافته برای گوگل (خبر، مسیر صفحه، سازمان، ویدیو)'],
        'sitemap' => [self::SEO, 'نقشه سایت، نقشه Google News و robots.txt'],
        'site_rss' => [self::SEO, 'فید RSS خود سایت (کل و هر دسته)'],
        'page_cache' => [self::SEO, 'کش کامل صفحه برای بازدیدکننده‌ی مهمان (با پاک شدن خودکار هنگام انتشار)'],
    ];

    public static function groupOf(string $key): string
    {
        return self::META[$key][0] ?? self::GENERAL;
    }

    public static function descriptionOf(string $key): string
    {
        return self::META[$key][1] ?? '';
    }
}
