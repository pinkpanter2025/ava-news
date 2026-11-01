<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * دسته‌بندی‌های خبر (درختی، دوزبانه، با حذف نرم)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->json('name'); // نام دوزبانه {fa, en}
            $table->json('slug'); // نشانی دوزبانه {fa, en}
            // ستون‌های مجازی برای جستجوی سریع با slug (ایندکس مستقیم روی json ممکن نیست)
            $table->string('slug_fa', 191)->nullable()->virtualAs("json_unquote(json_extract(`slug`, '$.fa'))")->index();
            $table->string('slug_en', 191)->nullable()->virtualAs("json_unquote(json_extract(`slug`, '$.en'))")->index();
            $table->foreignId('parent_id')->nullable()->constrained('categories')->nullOnDelete(); // دسته والد
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['is_active', 'sort_order']); // لیست دسته‌های فعال مرتب‌شده
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('categories');
    }
};
