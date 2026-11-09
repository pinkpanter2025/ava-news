<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * امنیت ورود پنل (فاز ۷):
 * - session_epoch: با تغییر رمز یا «باطل کردن نشست‌ها» یکی زیاد می‌شود و هر نشست پنل با عدد کهنه‌تر خارج می‌شود
 *   (مستقل از نوع ذخیره‌ی نشست: database، redis، file)؛
 * - آخرین ورود و ورود قبلی (زمان و IP) برای نمایش «آخرین ورود» در پروفایل.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedInteger('session_epoch')->default(0);
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip', 45)->nullable();
            $table->timestamp('previous_login_at')->nullable();
            $table->string('previous_login_ip', 45)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['session_epoch', 'last_login_at', 'last_login_ip', 'previous_login_at', 'previous_login_ip']);
        });
    }
};
