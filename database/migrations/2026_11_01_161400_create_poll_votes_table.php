<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * رأی‌های نظرسنجی با جلوگیری از رأی تکراری
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('poll_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('poll_id')->constrained()->cascadeOnDelete();
            $table->foreignId('poll_option_id')->constrained('poll_options')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('ip', 45)->nullable(); // فقط برای رأی مهمان ثبت می‌شود (برای کاربر عضو null)
            $table->timestamps();

            // هر کاربر عضو فقط یک رأی؛ هر آی‌پی مهمان فقط یک رأی (مقدار null در یکتایی نادیده گرفته می‌شود)
            $table->unique(['poll_id', 'user_id']);
            $table->unique(['poll_id', 'ip']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('poll_votes');
    }
};
