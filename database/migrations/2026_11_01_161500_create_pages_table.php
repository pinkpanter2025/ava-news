<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * صفحه‌های ثابت سایت (درباره ما، قوانین و ...)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pages', function (Blueprint $table) {
            $table->id();
            $table->json('title');
            $table->json('body');
            $table->json('slug');
            // ستون‌های مجازی برای جستجوی سریع با slug (ایندکس مستقیم روی json ممکن نیست)
            $table->string('slug_fa', 191)->nullable()->virtualAs("json_unquote(json_extract(`slug`, '$.fa'))")->index();
            $table->string('slug_en', 191)->nullable()->virtualAs("json_unquote(json_extract(`slug`, '$.en'))")->index();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pages');
    }
};
