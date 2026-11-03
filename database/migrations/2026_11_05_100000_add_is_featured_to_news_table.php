<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * «گزیده»: انتخاب دستی دبیر برای بخش گزیده‌ی صفحه اصلی.
     * ایندکس ترکیبی چون صفحه اصلی «خبرهای گزیده‌ی منتشرشده، جدیدترین اول» را می‌خواند.
     */
    public function up(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->boolean('is_featured')->default(false)->after('show_in_slider');
            $table->index(['is_featured', 'published_at']);
        });
    }

    public function down(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->dropIndex(['is_featured', 'published_at']);
            $table->dropColumn('is_featured');
        });
    }
};
