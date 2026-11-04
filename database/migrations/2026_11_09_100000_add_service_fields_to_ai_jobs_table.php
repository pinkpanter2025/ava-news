<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * فیلدهای ارتباط با سرویس هوش مصنوعی مستقل: شناسه‌ی کار روی سرویس، ارائه‌دهنده و مدل مصرف‌شده.
 * ارائه‌دهنده و مدل روی خود کار ثبت می‌شوند تا هزینه با قیمت همان مدل حساب شود (حتی اگر مدیر بعداً مدل را عوض کند).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_jobs', function (Blueprint $table) {
            $table->string('remote_id', 32)->nullable()->after('status')->index();
            $table->string('provider', 30)->nullable()->after('remote_id');
            $table->string('model', 80)->nullable()->after('provider');
        });
    }

    public function down(): void
    {
        Schema::table('ai_jobs', function (Blueprint $table) {
            $table->dropColumn(['remote_id', 'provider', 'model']);
        });
    }
};
