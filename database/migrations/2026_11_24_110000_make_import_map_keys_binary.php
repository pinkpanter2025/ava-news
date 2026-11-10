<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * کلید منبع در جدول نگاشت ورود باید دقیق (باینری) مقایسه شود.
 *
 * چرا: با collation پیش‌فرض (unicode_ci)، MySQL نیم‌فاصله، اعراب و حروف هم‌شکل را برابر می‌گیرد؛ پس دو برچسب متفاوت
 * (مثل «تنگهٔ هرمز» و «تنگه هرمز») کلید یکتای یک‌سان می‌شدند و ورود خبر با خطا رد می‌شد. شناسه‌های منبع هم حساس به حروف‌اند.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE import_map MODIFY source_key VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE import_map MODIFY source_key VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL');
        }
    }
};
