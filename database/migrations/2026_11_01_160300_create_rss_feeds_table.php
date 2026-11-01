<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * منبع‌های RSS برای خط تولید خودکار خبر
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rss_feeds', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('url', 2048);
            $table->foreignId('default_category_id')->nullable()->constrained('categories')->nullOnDelete(); // دسته پیش‌فرض اخبار این منبع
            $table->unsignedSmallInteger('fetch_interval_minutes')->default(30);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_fetched_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index(['is_active', 'last_fetched_at']); // پیدا کردن منبع‌های سررسید‌شده توسط زمان‌بند
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rss_feeds');
    }
};
