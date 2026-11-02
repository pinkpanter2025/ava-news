<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * نامک انگلیسی اختیاری برای برچسب.
 *
 * چرا ستون جدید و نه تبدیل slug به JSON: ستون slug فعلی (رشته یکتا، ساخته‌شده از نام فارسی) در داده و کد موجود
 * استفاده می‌شود و تبدیل آن خطر از دست رفتن یا خراب شدن داده دارد. این مهاجرت فقط «اضافه» می‌کند؛
 * مقدار null در MySQL با قید یکتا مشکلی ندارد، پس برچسب‌های بدون نامک انگلیسی هم‌زمان می‌توانند وجود داشته باشند.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tags', function (Blueprint $table) {
            $table->string('slug_en', 191)->nullable()->unique()->after('slug');
        });
    }

    public function down(): void
    {
        Schema::table('tags', function (Blueprint $table) {
            $table->dropUnique(['slug_en']);
            $table->dropColumn('slug_en');
        });
    }
};
