<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * اقلام قیمتی (دلار، سکه و ...)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_items', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->json('name'); // نام دوزبانه
            $table->string('unit', 50)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('show_in_ticker')->default(false); // نوار قیمت بالای سایت
            $table->boolean('show_in_table')->default(true); // جدول قیمت‌ها
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_items');
    }
};
