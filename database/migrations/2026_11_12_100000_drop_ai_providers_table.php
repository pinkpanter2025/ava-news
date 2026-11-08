<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * حذف جدول ارائه‌دهنده‌های هوش مصنوعی: کلید API دیگر هرگز در سایت اصلی نگه داشته نمی‌شود.
 * ارائه‌دهنده‌ها و کلیدشان فقط روی سرویس هوش مصنوعی مستقل (ai-service/) تنظیم می‌شوند و سایت فقط نام ارائه‌دهنده
 * و مدل را در تنظیمات (ai_service_provider و ai_service_model) نگه می‌دارد. هیچ جدول دیگری به این جدول وابسته نبود.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('ai_providers');
    }

    public function down(): void
    {
        Schema::create('ai_providers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('driver', 50);
            $table->string('model');
            $table->text('api_key')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });
    }
};
