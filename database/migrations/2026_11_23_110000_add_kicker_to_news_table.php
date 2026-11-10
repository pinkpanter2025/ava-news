<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * روتیتر خبر: عنوان کوتاه و اختیاری بالای تیتر (فارسی و انگلیسی، مثل بقیه‌ی متن‌های دوزبانه‌ی خبر در ستون JSON).
 * خبرهای موجود بدون روتیتر می‌مانند (null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->json('kicker')->nullable()->after('title');
        });
    }

    public function down(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->dropColumn('kicker');
        });
    }
};
