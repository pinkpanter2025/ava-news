<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * فوتر چندستونه: ستون «دسته‌بندی‌ها» یک منوی جدا (جایگاه footer_categories) در سازنده‌ی منو می‌شود.
 *
 * آیتم‌های اولیه از دسته‌های فعال سطح اول ساخته می‌شود تا فوتر خالی نماند؛ بعد از آن مدیر آزادانه ویرایش می‌کند.
 * منوی پاورقی قبلی دست‌نخورده می‌ماند و فقط اگر عنوانش هنوز پیش‌فرض بود، به «لینک‌های سریع» تغییر نام می‌دهد
 * (عنوان منو عنوان ستون فوتر است). هیچ داده‌ای پاک نمی‌شود.
 */
return new class extends Migration
{
    private const MAX_ITEMS = 6;

    public function up(): void
    {
        $categories = DB::table('categories')
            ->whereNull('parent_id')->whereNull('deleted_at')->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->limit(self::MAX_ITEMS)
            ->get(['id', 'name']);

        // نصب تازه (هنوز دسته‌ای نیست): منو و آیتم‌هایش را MenuSeeder می‌سازد تا منوی خالی نماند
        if ($categories->isNotEmpty() && ! DB::table('menus')->where('location', 'footer_categories')->exists()) {
            $menuId = DB::table('menus')->insertGetId([
                'location' => 'footer_categories',
                'title' => json_encode(['fa' => 'دسته‌بندی‌ها', 'en' => 'Categories'], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($categories as $index => $category) {
                DB::table('menu_items')->insert([
                    'menu_id' => $menuId,
                    'title' => $category->name,
                    'linkable_type' => 'App\Models\Category',
                    'linkable_id' => $category->id,
                    'sort_order' => $index + 1,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $footer = DB::table('menus')->where('location', 'footer')->first();
        $title = $footer === null ? null : json_decode((string) $footer->title, true);
        if (is_array($title) && ($title['fa'] ?? '') === 'منوی پاورقی') {
            $title['fa'] = 'لینک‌های سریع';
            if (($title['en'] ?? '') === 'Footer Menu') {
                $title['en'] = 'Quick Links';
            }
            DB::table('menus')->where('id', $footer->id)->update(['title' => json_encode($title, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // داده‌ی مدیر (منو و آیتم‌ها) هرگز خودکار پاک نمی‌شود
    }
};
