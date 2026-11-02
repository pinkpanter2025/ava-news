<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * پاسخ رسمی «آوا نیوز» به نظرها.
 * چرا ستون جدا: نام پاسخ‌دهنده (کاربر داخلی) نباید در سایت عمومی دیده شود؛ سایت با این پرچم نام ثابت «پاسخ آوا نیوز» را نشان می‌دهد.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->boolean('is_staff_reply')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->dropColumn('is_staff_reply');
        });
    }
};
