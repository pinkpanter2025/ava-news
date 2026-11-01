<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * آمار تجمیع‌شده بازدید روزانه
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visit_daily_stats', function (Blueprint $table) {
            $table->id();
            $table->morphs('visitable');
            $table->date('date');
            $table->unsignedBigInteger('views')->default(0);
            $table->unsignedBigInteger('unique_visitors')->default(0);

            $table->unique(['visitable_type', 'visitable_id', 'date'], 'visit_daily_stats_unique');
            $table->index('date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visit_daily_stats');
    }
};
