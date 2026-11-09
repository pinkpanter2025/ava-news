<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * زمان «آخرین دریافت موفق» و «آخرین خطا» جدا از «آخرین تلاش» (last_fetched_at).
 * چرا: پنل فقط آخرین تلاش را نشان می‌داد و مدیر نمی‌دید خبر آخر کی واقعاً دریافت شده یا خطا مال کی است.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rss_feeds', function (Blueprint $table): void {
            $table->timestamp('last_success_at')->nullable()->after('last_fetched_at');
            $table->timestamp('last_error_at')->nullable()->after('last_error');
        });
    }

    public function down(): void
    {
        Schema::table('rss_feeds', function (Blueprint $table): void {
            $table->dropColumn(['last_success_at', 'last_error_at']);
        });
    }
};
