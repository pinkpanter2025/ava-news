<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * قالب پارامتر thinking هر ارائه‌دهنده‌ی سفارشی (JSON اختیاری برای حالت روشن و خاموش).
 * خالی = پیش‌فرض {"thinking": {"type": "enabled"}} و {"thinking": {"type": "disabled"}}.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_custom_providers', function (Blueprint $table): void {
            $table->text('thinking_on')->nullable()->after('timeout');
            $table->text('thinking_off')->nullable()->after('thinking_on');
        });
    }

    public function down(): void
    {
        Schema::table('ai_custom_providers', function (Blueprint $table): void {
            $table->dropColumn(['thinking_on', 'thinking_off']);
        });
    }
};
