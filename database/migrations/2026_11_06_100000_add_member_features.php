<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * دو ویژگی جدید «ثبت‌نام اعضا» و «ورود اعضا» (پیش‌فرض روشن).
 * چرا migration: کلید ناموجود یعنی «خاموش»؛ بدون این ردیف‌ها، بعد از به‌روزرسانی سرور اعضا ناگهان قفل می‌شدند.
 * ردیف موجود (انتخاب مدیر) هرگز بازنویسی نمی‌شود.
 */
return new class extends Migration
{
    private const FEATURES = [
        'member_registration' => 'ثبت‌نام اعضا',
        'member_login' => 'ورود اعضا',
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
