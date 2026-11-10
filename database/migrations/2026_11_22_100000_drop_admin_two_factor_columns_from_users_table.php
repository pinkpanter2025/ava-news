<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * حذف ستون‌های ورود دومرحله‌ای پنل (اپلیکیشن TOTP).
 *
 * چرا: تصمیم قطعی مدیر پروژه (پایان فاز ۷) این است که ۲FA پنل اصلاً ساخته نشود؛ ورود پنل = شناسه + رمز + کپچا.
 * فقط همین دو ستون حذف می‌شوند و بقیه‌ی داده‌ی کاربران دست‌نخورده می‌ماند. ستون‌های two_factor_* فورتیفای
 * مال سایت عمومی‌اند و اینجا لمس نمی‌شوند.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'app_authentication_secret')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['app_authentication_secret', 'app_authentication_recovery_codes']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('app_authentication_secret')->nullable()->after('two_factor_confirmed_at');
            $table->text('app_authentication_recovery_codes')->nullable()->after('app_authentication_secret');
        });
    }
};
