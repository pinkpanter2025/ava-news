<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * منبع‌های دریافت خودکار قیمت (ارز، طلا و ...)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_sources', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('url', 2048);
            $table->string('method', 10)->default('GET'); // روش درخواست HTTP
            $table->unsignedSmallInteger('fetch_interval_minutes')->default(15);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_fetched_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index(['is_active', 'last_fetched_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_sources');
    }
};
