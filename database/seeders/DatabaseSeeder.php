<?php

namespace Database\Seeders;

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
        ]);
    }
}
