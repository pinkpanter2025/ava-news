<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ایندکس‌های ترکیبی برای کوئری‌های پرتکرار سایت عمومی (بررسی طرح اجرا).
 *
 * - page_visits: «پربازدیدترین»/«داغ‌ترین» هم بازدیدهای بازه را می‌شمارد و هم شناسه‌های یکتای بازدیدشده را می‌گیرد.
 *   ایندکس قبلی فقط (نوع، شناسه) بود و برای هر خبر همه‌ی بازدیدهای تاریخچه را می‌خواند؛ این دو ایندکس هر دو کوئری را «پوششی» می‌کنند.
 * - news: صفحه‌ی نویسنده بر اساس (نویسنده، وضعیت، تاریخ انتشار) فیلتر و مرتب می‌شود؛ پیش‌تر فقط author_id ایندکس بود.
 * ایندکس‌های قبلی دست نمی‌خورند.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('page_visits', function (Blueprint $table): void {
            $table->index(['visitable_type', 'visited_at', 'visitable_id'], 'page_visits_type_time_id');
            $table->index(['visitable_type', 'visitable_id', 'visited_at'], 'page_visits_type_id_time');
        });

        Schema::table('news', function (Blueprint $table): void {
            $table->index(['author_id', 'status', 'published_at'], 'news_author_status_published');
        });
    }

    public function down(): void
    {
        Schema::table('page_visits', function (Blueprint $table): void {
            $table->dropIndex('page_visits_type_time_id');
            $table->dropIndex('page_visits_type_id_time');
        });

        Schema::table('news', function (Blueprint $table): void {
            $table->dropIndex('news_author_status_published');
        });
    }
};
