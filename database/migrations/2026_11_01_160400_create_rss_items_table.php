<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * آیتم‌های خام دریافت‌شده از RSS، قبل از بازنویسی با هوش مصنوعی
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rss_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rss_feed_id')->constrained()->cascadeOnDelete();
            $table->string('guid', 500); // شناسه آیتم در خود فید
            $table->string('original_title', 500);
            $table->longText('original_body')->nullable();
            $table->string('original_url', 2048);
            $table->string('fingerprint', 64)->index(); // هش محتوا برای تشخیص خبر تکراری بین منبع‌ها
            $table->string('status', 20)->default('new')->index();
            $table->timestamps();

            $table->unique(['rss_feed_id', 'guid']); // یک آیتم فید دوبار ثبت نشود
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rss_items');
    }
};
