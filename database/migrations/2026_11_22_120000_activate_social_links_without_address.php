<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * شبکه‌های بدون آدرس روشن می‌شوند تا آیکونشان (کم‌رنگ و غیرقابل کلیک) در فوتر دیده شود.
 *
 * چرا: پیش‌تر انتقال‌دهنده‌ی تنظیمات قدیمی، شبکه‌ی بدون آدرس را فقط به‌خاطر نداشتن آدرس خاموش می‌کرد. طبق قاعده‌ی
 * تازه‌ی مدیر پروژه، هر شبکه‌ی تعریف‌شده همیشه نمایش داده می‌شود. شبکه‌ای که آدرس دارد و مدیر دستی خاموشش کرده
 * دست‌نخورده می‌ماند. رشته‌ی خالی هم به null (معنی «بدون لینک») تبدیل می‌شود.
 * با DB و نه مدل: migration نباید به رفتار آینده‌ی مدل وابسته باشد؛ کش فهرست عمومی (همان کلید SocialLinkService) پاک می‌شود.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('social_links')
            ->where(fn ($query) => $query->whereNull('url')->orWhere('url', ''))
            ->update(['url' => null, 'is_active' => true]);

        Cache::forget('ava:social-links');
    }

    public function down(): void
    {
        // برگشت‌ناپذیر عمدی: نمی‌دانیم کدام ردیف پیش‌تر خاموش بوده است؛ با این حال داده‌ای از دست نمی‌رود
    }
};
