<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تاریخچه قیمت‌ها (ثبت دستی یا از منبع خودکار)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('price_item_id')->constrained()->cascadeOnDelete();
            $table->decimal('price', 20, 2);
            $table->decimal('change_percent', 8, 2)->nullable();
            $table->string('source', 20)->default('manual'); // manual یا source
            $table->foreignId('price_source_id')->nullable()->constrained('price_sources')->nullOnDelete(); // فقط وقتی source=source
            $table->timestamp('recorded_at')->index();

            $table->index(['price_item_id', 'recorded_at']); // آخرین قیمت هر قلم
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_history');
    }
};
