<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * جدول اصلی اخبار (دوزبانه، با حذف نرم)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('news', function (Blueprint $table) {
            $table->id();
            $table->json('title');
            $table->json('lead')->nullable(); // لید خبر
            $table->json('body');
            $table->json('slug');
            // ستون‌های مجازی برای جستجوی سریع با slug (ایندکس مستقیم روی json ممکن نیست)
            $table->string('slug_fa', 191)->nullable()->virtualAs("json_unquote(json_extract(`slug`, '$.fa'))")->index();
            $table->string('slug_en', 191)->nullable()->virtualAs("json_unquote(json_extract(`slug`, '$.en'))")->index();
            $table->json('seo_title')->nullable();
            $table->json('seo_description')->nullable();
            $table->string('type', 20)->default('text'); // text, video, podcast, infographic
            $table->string('status', 20)->default('draft')->index();
            $table->boolean('is_breaking')->default(false)->index();
            $table->foreignId('category_id')->constrained('categories')->restrictOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('featured_media_id')->nullable()->constrained('media')->nullOnDelete();
            $table->timestamp('published_at')->nullable()->index(); // قابل ویرایش دستی توسط مدیر
            $table->unsignedBigInteger('views_count')->default(0);
            $table->unsignedSmallInteger('reading_time')->default(0); // دقیقه
            $table->boolean('is_auto_generated')->default(false);
            $table->foreignId('rss_item_id')->nullable()->constrained('rss_items')->nullOnDelete();
            $table->string('source_url', 2048)->nullable(); // فقط برای استفاده داخلی، در سایت نمایش داده نمی‌شود
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'published_at']); // لیست اخبار منتشرشده مرتب‌شده بر اساس تاریخ
            $table->index(['category_id', 'status', 'published_at']); // صفحه دسته‌بندی
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('news');
    }
};
