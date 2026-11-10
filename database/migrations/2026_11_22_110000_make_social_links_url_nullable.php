<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * آدرس شبکه‌ی اجتماعی اختیاری می‌شود.
 *
 * چرا: آیکون هر شبکه‌ی تعریف‌شده در فوتر همیشه دیده می‌شود؛ بدون آدرس کم‌رنگ و غیرقابل کلیک است و با وارد کردن
 * آدرس در پنل خودکار فعال می‌شود. ردیف‌های موجود (همه آدرس دارند) دست‌نخورده می‌مانند.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_links', function (Blueprint $table) {
            $table->string('url', 255)->nullable()->change();
        });
    }

    public function down(): void
    {
        // ردیف بدون آدرس با ستون اجباری جور نیست؛ رشته‌ی خالی همان معنی «بدون لینک» را نگه می‌دارد
        DB::table('social_links')->whereNull('url')->update(['url' => '']);

        Schema::table('social_links', function (Blueprint $table) {
            $table->string('url', 255)->nullable(false)->change();
        });
    }
};
