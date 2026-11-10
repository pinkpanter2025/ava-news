<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * حذف ستون‌های ورود دومرحله‌ای اعضای سایت (Fortify).
 *
 * چرا: تصمیم قطعی مدیر پروژه (فاز ۸) این است که ورود دومرحله‌ای، چه پنل و چه اعضا، اصلاً نباشد.
 * فقط همین سه ستون حذف می‌شوند؛ ایمیل، رمز و بقیه‌ی داده‌ی کاربران دست‌نخورده می‌ماند.
 */
return new class extends Migration
{
    private const COLUMNS = ['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'];

    public function up(): void
    {
        $existing = array_values(array_filter(self::COLUMNS, fn (string $column): bool => Schema::hasColumn('users', $column)));

        if ($existing === []) {
            return;
        }

        Schema::table('users', function (Blueprint $table) use ($existing) {
            $table->dropColumn($existing);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('two_factor_secret')->after('password')->nullable();
            $table->text('two_factor_recovery_codes')->after('two_factor_secret')->nullable();
            $table->timestamp('two_factor_confirmed_at')->after('two_factor_recovery_codes')->nullable();
        });
    }
};
