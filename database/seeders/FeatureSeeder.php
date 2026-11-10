<?php

namespace Database\Seeders;

use App\Models\Feature;
use Illuminate\Database\Seeder;

/** ویژگی‌های قابل روشن و خاموش سایت */
class FeatureSeeder extends Seeder
{
    /** @var array<string, string> کلید => عنوان فارسی */
    private const FEATURES = [
        'breaking_ticker' => 'نوار خبر فوری',
        'price_ticker' => 'نوار قیمت‌ها',
        'price_table_economy' => 'جدول قیمت‌ها در صفحه اقتصاد',
        'home_slider' => 'اسلایدر صفحه اصلی',
        'most_viewed' => 'پربازدیدترین‌ها',
        'hottest_news' => 'داغ‌ترین خبرها',
        'show_author' => 'نمایش نویسنده',
        'show_views' => 'نمایش تعداد بازدید',
        'show_date' => 'نمایش تاریخ',
        'reading_time' => 'زمان مطالعه',
        'font_resize' => 'تغییر اندازه قلم',
        'print_version' => 'نسخه چاپی',
        'short_link' => 'لینک کوتاه',
        'share_buttons' => 'دکمه‌های اشتراک‌گذاری',
        'related_news' => 'اخبار مرتبط',
        'comments' => 'نظرات',
        'polls' => 'نظرسنجی',
        'newsletter' => 'خبرنامه',
        'dark_mode' => 'حالت تیره',
        'language_switch' => 'تغییر زبان',
        'social_links' => 'شبکه‌های اجتماعی',
        'ads' => 'تبلیغات',
        'last_updated' => 'زمان آخرین به‌روزرسانی',
        'news_updated_at' => 'نمایش زمان به‌روزرسانی خبر',
        'member_registration' => 'ثبت‌نام اعضا',
        'member_login' => 'ورود اعضا',
        'auto_prices' => 'دریافت خودکار قیمت',
        'auto_rss' => 'دریافت خودکار RSS',
        'ai_pipeline' => 'خط تولید هوش مصنوعی',
        'daily_digest' => 'خلاصه‌ی روزانه‌ی خبرنامه',
        'structured_data' => 'داده ساختاریافته (JSON-LD)',
        'sitemap' => 'نقشه سایت و robots.txt',
        'site_rss' => 'فید RSS سایت',
        'page_cache' => 'کش کامل صفحه برای مهمان‌ها',
    ];

    public function run(): void
    {
        foreach (self::FEATURES as $key => $title) {
            // is_enabled فقط در ساخت اولیه ست می‌شود؛ انتخاب بعدی مدیر حفظ می‌شود
            Feature::firstOrCreate(['key' => $key], ['title' => $title, 'is_enabled' => true]);
        }
    }
}
