<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * استفاده از رسانه در خبرها (تصویر اصلی و تصاویر داخل متن).
 * چرا جدول: جستجوی مسیر تصویر داخل متن JSON همه خبرها گران است؛ این جدول هنگام ذخیره خبر پر می‌شود
 * و «استفاده در خبرها» و قفل حذف رسانه با یک join ساده از آن می‌خوانند. هر جفت رسانه/خبر یک ردیف دارد.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_news', function (Blueprint $table) {
            $table->id();
            $table->foreignId('media_id')->constrained('media')->cascadeOnDelete();
            $table->foreignId('news_id')->constrained('news')->cascadeOnDelete();
            $table->string('usage', 10); // featured | body | both
            $table->timestamps();

            $table->unique(['media_id', 'news_id']);
            $table->index('news_id'); // همگام‌سازی همه ردیف‌های یک خبر
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_news');
    }
};
