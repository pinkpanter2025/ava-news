<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * سبک نمایش هر دسته در صفحه اصلی (مقدار CategoryHomeStyle). خالی = خودکار: سبک‌ها طوری چیده می‌شوند
 * که دو بلوک پشت‌سرهم یک‌شکل نباشند. ستون جدید است و داده‌ی موجود دست نمی‌خورد.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->string('home_style', 30)->nullable()->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('home_style');
        });
    }
};
