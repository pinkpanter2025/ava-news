<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * رمز موقت: وقتی مدیر کل رمز کاربر را تعیین یا بازنشانی می‌کند (بدون ایمیل)، کاربر باید در اولین ورود رمز خودش را بگذارد.
     * پیش‌فرض false است تا کاربران فعلی تحت تأثیر قرار نگیرند.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('must_change_password')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('must_change_password');
        });
    }
};
