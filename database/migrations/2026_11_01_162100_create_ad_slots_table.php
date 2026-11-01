<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * جایگاه‌های تبلیغاتی
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_slots', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique(); // کلید جایگاه در قالب سایت
            $table->string('title');
            $table->string('size', 30)->nullable(); // مثل 728x90
            $table->string('type', 20); // image یا code
            $table->string('image')->nullable();
            $table->text('code')->nullable();
            $table->string('url', 2048)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_slots');
    }
};
