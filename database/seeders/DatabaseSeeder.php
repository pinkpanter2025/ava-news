<?php

namespace Database\Seeders;

use App\Services\FeatureService;
use App\Services\SettingService;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * همه seeder ها idempotent هستند؛ ترتیب بر اساس وابستگی است
     * (منوها به دسته‌ها و صفحات لینک می‌دهند).
     */
    public function run(): void
    {
        $this->call([
            RolesAndPermissionsSeeder::class,
            CategorySeeder::class,
            FeatureSeeder::class,
            SettingSeeder::class,
            PriceItemSeeder::class,
            PageSeeder::class,
            MenuSeeder::class,
            AdSlotSeeder::class,
            SocialLinkSeeder::class,
            EditorialUserSeeder::class,
        ]);

        // ریشه کش کهنه: WithoutModelEvents بالا رویدادهای saved مدل Feature و Setting را خاموش می‌کند،
        // و همان رویدادها کش ویژگی‌ها و تنظیمات را پاک می‌کردند. پس اگر کش قبل از seed (مثلاً با جدول خالی)
        // پر شده بود، تا همیشه کهنه می‌ماند (rememberForever). اینجا دستی پاک می‌شود.
        FeatureService::flush();
        SettingService::flush();
    }
}
