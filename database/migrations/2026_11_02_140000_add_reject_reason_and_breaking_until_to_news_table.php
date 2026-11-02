<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * دو ستون گردش کار خبر:
 * - reject_reason: دلیل رد توسط دبیر (خبرنگار آن را در فهرست و صفحه ویرایش می‌بیند)
 * - breaking_until: پایان نمایش «خبر فوری»؛ بعد از این زمان خبر دیگر فوری حساب نمی‌شود
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->text('reject_reason')->nullable()->after('status');
            $table->timestamp('breaking_until')->nullable()->after('is_breaking');

            // بخش «خبر فوری» سایت: فقط خبرهای فوریِ منقضی‌نشده را می‌خواند
            $table->index(['is_breaking', 'breaking_until']);
        });
    }

    public function down(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->dropIndex(['is_breaking', 'breaking_until']);
            $table->dropColumn(['reject_reason', 'breaking_until']);
        });
    }
};
