<?php

namespace Database\Seeders;

use App\Models\Page;
use Illuminate\Database\Seeder;

/** صفحات ثابت سایت */
class PageSeeder extends Seeder
{
    /** @return list<array{title: array<string, string>, slug: array<string, string>, body: array<string, string>, show_contact_form?: bool}> */
    private function pages(): array
    {
        return [
            [
                'title' => ['fa' => 'درباره ما', 'en' => 'About Us'],
                'slug' => ['fa' => 'درباره-ما', 'en' => 'about-us'],
                'body' => [
                    'fa' => '<p>آوا نیوز رسانه‌ای خبری است که اخبار سیاسی، اقتصادی و بین‌المللی را سریع و دقیق منتشر می‌کند.</p>',
                    'en' => '<p>Ava News is a news outlet that publishes political, economic and international news quickly and accurately.</p>',
                ],
            ],
            [
                'title' => ['fa' => 'تماس با ما', 'en' => 'Contact Us'],
                'slug' => ['fa' => 'تماس-با-ما', 'en' => 'contact-us'],
                'body' => [
                    'fa' => '<p>برای ارتباط با تحریریه یا ارسال پیشنهاد و انتقاد، از فرم تماس استفاده کنید.</p>',
                    'en' => '<p>To reach the newsroom or send feedback, please use the contact form.</p>',
                ],
                // فرم و اطلاعات تماس زیر متن همین صفحه می‌آید
                'show_contact_form' => true,
            ],
        ];
    }

    public function run(): void
    {
        foreach ($this->pages() as $page) {
            // کلید یکتا ستون‌های مجازی slug_fa و slug_en است؛ صفحه حذف‌نرم‌شده هم دوباره ساخته نمی‌شود
            // و اگر مدیر یکی از نامک‌ها را در پنل عوض کرده باشد، هنوز همان صفحه شناخته می‌شود (وگرنه درج تکراری خطای یکتایی می‌داد)
            $exists = Page::withTrashed()
                ->where(fn ($query) => $query->where('slug_fa', $page['slug']['fa'])->orWhere('slug_en', $page['slug']['en']))
                ->exists();

            if (! $exists) {
                Page::create([...$page, 'is_active' => true]);
            }
        }
    }
}
