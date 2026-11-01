<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ثبت خام بازدیدها (برای تجمیع روزانه)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('page_visits', function (Blueprint $table) {
            $table->id();
            $table->nullableMorphs('visitable'); // خبر، دسته و ...؛ برای صفحه‌هایی مثل خانه خالی است
            $table->string('path', 500);
            $table->string('visitor_hash', 64); // هش آی‌پی و مرورگر؛ بدون ذخیره اطلاعات شخصی خام
            $table->string('referrer', 2048)->nullable();
            $table->timestamp('visited_at')->index();

            $table->index(['visitor_hash', 'visited_at']); // شمارش بازدیدکننده یکتا
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('page_visits');
    }
};
