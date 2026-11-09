<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ویژگی‌های فاز سئو و سرعت (همه پیش‌فرض روشن).
 * چرا migration: کلید ناموجود یعنی «خاموش»؛ بدون این ردیف‌ها بعد از به‌روزرسانی سرور، نقشه سایت و کش ناگهان خاموش می‌شدند.
 * ردیف موجود (انتخاب مدیر) هرگز بازنویسی نمی‌شود.
 */
return new class extends Migration
{
    private const FEATURES = [
        'structured_data' => 'داده ساختاریافته (JSON-LD)',
        'sitemap' => 'نقشه سایت و robots.txt',
        'site_rss' => 'فید RSS سایت',
        'page_cache' => 'کش کامل صفحه برای مهمان‌ها',
    ];

    public function up(): void
    {
        foreach (self::FEATURES as $key => $title) {
            if (! DB::table('features')->where('key', $key)->exists()) {
                DB::table('features')->insert(['key' => $key, 'title' => $title, 'is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        DB::table('features')->whereIn('key', array_keys(self::FEATURES))->delete();
    }
};
