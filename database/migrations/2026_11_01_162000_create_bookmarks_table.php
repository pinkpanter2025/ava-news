<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ذخیره‌شده‌های کاربران
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bookmarks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('news_id')->constrained('news')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'news_id']); // یک خبر برای یک کاربر فقط یک‌بار ذخیره شود
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bookmarks');
    }
};
