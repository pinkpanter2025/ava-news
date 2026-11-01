<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * دیدگاه‌ها (مهمان یا کاربر، پاسخ تودرتو، با حذف نرم)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('news_id')->constrained('news')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // برای مهمان خالی است
            $table->foreignId('parent_id')->nullable()->constrained('comments')->nullOnDelete();
            $table->string('guest_name')->nullable();
            $table->string('guest_email')->nullable();
            $table->text('body');
            $table->string('status', 20)->default('pending')->index();
            $table->string('ip', 45)->nullable(); // پشتیبانی از IPv6
            $table->timestamps();
            $table->softDeletes();

            $table->index(['news_id', 'status', 'created_at']); // دیدگاه‌های تأییدشده یک خبر
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comments');
    }
};
