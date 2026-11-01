<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * افزودن آواتار و وضعیت فعال بودن به کاربران (ستون‌های دومرحله‌ای قبلاً در migration دیگری ساخته شده‌اند)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('avatar')->nullable()->after('email_verified_at'); // مسیر تصویر پروفایل
            $table->boolean('is_active')->default(true)->index()->after('avatar'); // مسدودسازی کاربر بدون حذف
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['is_active']);
            $table->dropColumn(['avatar', 'is_active']);
        });
    }
};
