<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * آی‌پی عامل هر رویداد در لاگ فعالیت. ستون جدا (نه داخل properties) تا فیلتر و نمایش همه رویدادها یکسان باشد؛
     * مقدارش هنگام ثبت رویداد از درخواست جاری پر می‌شود (دستورهای کنسول و صف خالی می‌مانند).
     * ردیف‌های قبلی خالی می‌مانند (null) و چیزی از آن‌ها پاک یا تغییر نمی‌کند.
     */
    public function up(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            $table->string('ip_address', 45)->nullable()->after('causer_id');
        });
    }

    public function down(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            $table->dropColumn('ip_address');
        });
    }
};
