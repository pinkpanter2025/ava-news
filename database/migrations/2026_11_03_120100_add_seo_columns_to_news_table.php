<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ستون‌های سئوی خبر.
     * focus_keyword: کلمه کلیدی اصلی دوزبانه (json، مثل بقیه فیلدهای متنی).
     * seo_score: امتیاز ۰ تا ۱۰۰ نسخه فارسی هنگام ذخیره (برای مرتب‌سازی و فیلتر بهینه‌ساز؛ ایندکس‌دار).
     * seo_issues: کلید معیارهای رد‌شده‌ی نسخه فارسی (json)، تا فیلتر «نوع ایراد» بدون تحلیل دوباره متن ممکن باشد.
     */
    public function up(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->json('focus_keyword')->nullable()->after('seo_description');
            $table->unsignedTinyInteger('seo_score')->nullable()->after('focus_keyword');
            $table->json('seo_issues')->nullable()->after('seo_score');
            $table->index(['status', 'seo_score'], 'news_status_seo_score_index');
        });
    }

    public function down(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->dropIndex('news_status_seo_score_index');
            $table->dropColumn(['focus_keyword', 'seo_score', 'seo_issues']);
        });
    }
};
