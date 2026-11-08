<?php

namespace Database\Seeders;

use App\Enums\AdSlotType;
use App\Models\AdSlot;
use Illuminate\Database\Seeder;

/**
 * پنج جایگاه ثابت تبلیغات.
 * firstOrCreate: جایگاه موجود (با تصویر، کد یا تاریخ تنظیم‌شده‌ی مدیر) هرگز بازنویسی نمی‌شود.
 * همه غیرفعال ساخته می‌شوند تا تا زمانی که تبلیغی تنظیم نشده چیزی در سایت نمایش داده نشود.
 */
class AdSlotSeeder extends Seeder
{
    /** @return list<array{key: string, title: string, size: string}> */
    private function slots(): array
    {
        return [
            ['key' => 'home_top', 'title' => 'بالای صفحه اصلی', 'size' => '970x90'],
            ['key' => 'home_sidebar', 'title' => 'ستون کناری صفحه اصلی', 'size' => '300x250'],
            ['key' => 'home_sidebar_2', 'title' => 'ستون کناری صفحه اصلی (دوم)', 'size' => '300x250'],
            ['key' => 'article_sidebar', 'title' => 'ستون کناری صفحه خبر', 'size' => '300x250'],
            ['key' => 'category_sidebar', 'title' => 'ستون کناری صفحه دسته', 'size' => '300x250'],
            ['key' => 'mobile_home', 'title' => 'موبایل - صفحه اصلی', 'size' => '320x100'],
        ];
    }

    public function run(): void
    {
        foreach ($this->slots() as $slot) {
            AdSlot::firstOrCreate(
                ['key' => $slot['key']],
                ['title' => $slot['title'], 'size' => $slot['size'], 'type' => AdSlotType::Image, 'is_active' => false],
            );
        }
    }
}
