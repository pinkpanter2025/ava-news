<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * آیتم‌های اسلایدر صفحه اصلی
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('slider_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('news_id')->constrained('news')->cascadeOnDelete();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamp('active_until')->nullable(); // پس از این زمان از اسلایدر خارج می‌شود
            $table->timestamps();

            $table->index(['sort_order', 'active_until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('slider_items');
    }
};
