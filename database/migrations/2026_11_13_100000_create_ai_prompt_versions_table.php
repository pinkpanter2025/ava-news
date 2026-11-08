<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تاریخچه‌ی نسخه‌های دستورهای هوش مصنوعی و قوانین تحریریه (هر ذخیره‌ی تغییرکرده یک نسخه).
 * نسخه‌ها فقط اضافه می‌شوند؛ مدیر هر نسخه را در فرم برمی‌گرداند و با «ذخیره» دوباره فعال می‌کند.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_prompt_versions', function (Blueprint $table) {
            $table->id();
            $table->string('prompt_key', 40); // rewrite، headline، taxonomy، seo، translate یا ai_editorial_rules
            $table->text('body');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['prompt_key', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_prompt_versions');
    }
};
