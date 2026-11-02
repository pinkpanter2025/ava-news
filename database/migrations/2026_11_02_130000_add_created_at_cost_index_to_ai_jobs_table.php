<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** ایندکس ترکیبی برای جمع هزینه روزانه داشبورد (فیلتر created_at و خواندن cost از خود ایندکس) */
    public function up(): void
    {
        Schema::table('ai_jobs', function (Blueprint $table) {
            $table->index(['created_at', 'cost'], 'ai_jobs_created_at_cost_index');
        });
    }

    public function down(): void
    {
        Schema::table('ai_jobs', function (Blueprint $table) {
            $table->dropIndex('ai_jobs_created_at_cost_index');
        });
    }
};
