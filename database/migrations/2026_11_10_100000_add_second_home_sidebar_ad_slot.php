<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * جایگاه دوم ستون کناری صفحه اصلی (زیر «گزیده»)؛ غیرفعال ساخته می‌شود تا مدیر تبلیغ بگذارد.
 * ردیف موجود هرگز بازنویسی نمی‌شود.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('ad_slots')->where('key', 'home_sidebar_2')->exists()) {
            DB::table('ad_slots')->insert([
                'key' => 'home_sidebar_2',
                'title' => 'ستون کناری صفحه اصلی (دوم)',
                'size' => '300x250',
                'type' => 'image',
                'is_active' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('ad_slots')->where('key', 'home_sidebar_2')->delete();
    }
};
