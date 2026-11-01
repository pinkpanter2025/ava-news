<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * کتابخانه رسانه (تصویر، ویدیو، صوت) با اندازه‌های مختلف
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media', function (Blueprint $table) {
            $table->id();
            $table->string('path');
            $table->string('disk', 50)->default('public');
            $table->string('mime', 100);
            $table->unsignedBigInteger('size'); // بایت
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->json('alt')->nullable(); // متن جایگزین دوزبانه
            $table->json('sizes')->nullable(); // مسیر نسخه‌های ریسایز‌شده
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media');
    }
};
