<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

/** تنظیمات پیش‌فرض سایت */
class SettingSeeder extends Seeder
{
    /** @return array<string, mixed> */
    private function defaults(): array
    {
        return [
            'site_name' => ['fa' => 'آوا نیوز', 'en' => 'Ava News'],
            'site_tagline' => ['fa' => 'خبر دقیق، تحلیل روشن', 'en' => 'Accurate news, clear analysis'],
            'footer_text' => [
                'fa' => 'آوا نیوز؛ رسانه خبری مستقل با پوشش سیاست، اقتصاد و بین‌الملل.',
                'en' => 'Ava News: an independent news outlet covering politics, economy and world affairs.',
            ],
            // لینک شبکه‌های اجتماعی عمداً خالی است تا مدیر در پنل پر کند
            'social_telegram' => '',
            'social_instagram' => '',
            'social_x' => '',
            'social_eitaa' => '',
            // معرفی کوتاه و اطلاعات تماس سایت (در پنل: تنظیمات سایت)
            'short_intro' => ['fa' => '', 'en' => ''],
            'contact_email' => '',
            'contact_phone' => '',
            'contact_address' => ['fa' => '', 'en' => ''],
            // مسیر لوگو و favicon روی دیسک public؛ خالی یعنی تنظیم نشده
            'logo_light' => '',
            'logo_dark' => '',
            'favicon' => '',
            'ai_daily_budget_usd' => 1,
            'slider_count' => 5,
            // مدت نمایش «خبر فوری» (ساعت) از لحظه فوری شدن خبر
            'breaking_hours' => 6,
            // مدت نگهداری بازدیدهای خام (روز)؛ آمار روزانه همیشه می‌ماند
            'visit_retention_days' => 90,
            // آستانه‌ی شباهت تیتر برای حذف خبر تکراری RSS (درصد)
            'rss_title_similarity' => 85,
            // ساعت ارسال خلاصه‌ی روزانه‌ی خبرنامه (۰ تا ۲۳)
            'newsletter_digest_hour' => 20,
        ];
    }

    public function run(): void
    {
        foreach ($this->defaults() as $key => $value) {
            // مقدار موجود (ویرایش‌شده توسط مدیر) دست نمی‌خورد
            Setting::firstOrCreate(['key' => $key], ['value' => $value]);
        }
    }
}
