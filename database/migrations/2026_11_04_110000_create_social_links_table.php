<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * شبکه‌های اجتماعی پویا (جایگزین چهار کلید ثابت social_* در تنظیمات).
     * icon کلید آیکون آماده است یا «custom» برای SVG پاک‌سازی‌شده‌ی آپلودی (مسیر در custom_icon).
     */
    public function up(): void
    {
        Schema::create('social_links', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->string('url', 255);
            $table->string('icon', 30);
            $table->string('custom_icon', 120)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            // فهرست عمومی: فقط فعال‌ها به ترتیب
            $table->index(['is_active', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_links');
    }
};
