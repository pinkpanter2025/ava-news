<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * شمارنده‌ی خطای پیاپی فید (برای هشدار در داشبورد) و هش آدرس آیتم برای تشخیص تکراری سریع.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rss_feeds', function (Blueprint $table) {
            $table->unsignedSmallInteger('consecutive_failures')->default(0)->after('last_error');
        });

        Schema::table('rss_items', function (Blueprint $table) {
            // هش آدرس (آدرس خام ۲۰۴۸ نویسه‌ای قابل ایندکس نیست)؛ برای تشخیص سریع آیتم تکراری با لینک
            $table->string('url_hash', 64)->nullable()->after('original_url')->index();
        });
    }

    public function down(): void
    {
        Schema::table('rss_items', function (Blueprint $table) {
            $table->dropColumn('url_hash');
        });

        Schema::table('rss_feeds', function (Blueprint $table) {
            $table->dropColumn('consecutive_failures');
        });
    }
};
