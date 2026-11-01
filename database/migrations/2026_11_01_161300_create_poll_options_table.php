<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * گزینه‌های نظرسنجی
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('poll_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('poll_id')->constrained()->cascadeOnDelete();
            $table->json('title'); // متن دوزبانه گزینه
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedInteger('votes_count')->default(0); // شمارنده کش‌شده برای جلوگیری از count سنگین
            $table->timestamps();

            $table->index(['poll_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('poll_options');
    }
};
