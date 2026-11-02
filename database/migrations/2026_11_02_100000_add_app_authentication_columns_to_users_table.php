<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ستون‌های ورود دومرحله‌ای پنل Filament (اپلیکیشن TOTP).
 *
 * چرا ستون جدا و نه استفاده مجدد از two_factor_* فورتیفای:
 * - قالب ذخیره متفاوت است: Filament کدهای بازیابی را هش می‌کند ولی فورتیفای خود کد را رمزنگاری می‌کند؛
 *   اشتراک ستون باعث خراب شدن داده یکی از دو سیستم می‌شود.
 * - ۲FA پنل باید مستقل از ۲FA اختیاری سایت عمومی باشد (غیرفعال کردن یکی، دیگری را خاموش نکند).
 * text چون مقدار رمزنگاری‌شده (cast encrypted) طولانی‌تر از ۲۵۵ کاراکتر می‌شود.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('app_authentication_secret')->nullable()->after('two_factor_confirmed_at');
            $table->text('app_authentication_recovery_codes')->nullable()->after('app_authentication_secret');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['app_authentication_secret', 'app_authentication_recovery_codes']);
        });
    }
};
