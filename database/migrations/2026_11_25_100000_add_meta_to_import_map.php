<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * اطلاعات تکمیلی هر ردیف نگاشت ورود (فقط جدول نگاشت، نه جدول‌های محتوا).
 * چرا: دستور ava:fetch-old-images آدرس واقعی خبر در سایت قبلی، مسیر عکس و وضعیت دانلود هر خبر را اینجا نگه می‌دارد
 * تا کار بعد از قطع شدن ادامه پیدا کند و خبر انجام‌شده دوباره دانلود نشود.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_map', function (Blueprint $table) {
            $table->json('meta')->nullable()->after('created');
        });
    }

    public function down(): void
    {
        Schema::table('import_map', function (Blueprint $table) {
            $table->dropColumn('meta');
        });
    }
};
