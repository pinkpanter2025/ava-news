<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ابزار «جایگزینی متن» پنل: هر اجرا و تک‌تک تغییرهایش.
 *
 * چرا جدول تغییرها جدا و با متن قبل و بعد: «برگرداندن این جایگزینی» باید دقیقاً همان فیلدهایی را برگرداند که این اجرا
 * عوض کرد، و اگر کسی بعداً همان فیلد را دستی ویرایش کرده باشد، روی کار او ننویسد (مقایسه با متن «بعد»).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('text_replacement_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('find', 500);
            $table->string('replace', 500);
            // گزینه‌ها: کل کلمه، حساس به حروف، محدوده‌ها، نامک‌ها، موارد تیک‌برداشته
            $table->json('options');
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('processed')->default(0);
            $table->unsignedInteger('changed')->default(0);
            $table->unsignedInteger('occurrences')->default(0);
            $table->string('error', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('reverted_at')->nullable();
            $table->foreignId('reverted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'id']);
        });

        Schema::create('text_replacement_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('text_replacement_runs')->cascadeOnDelete();
            // کلید مورد: «محدوده|شناسه|فیلد|زبان» (برای تنظیمات به‌جای شناسه، کلید تنظیم)
            $table->string('item_key', 191);
            $table->longText('before');
            $table->longText('after');
            $table->unsignedInteger('occurrences')->default(0);
            $table->boolean('reverted')->default(false);
            $table->timestamps();

            $table->index(['run_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('text_replacement_changes');
        Schema::dropIfExists('text_replacement_runs');
    }
};
