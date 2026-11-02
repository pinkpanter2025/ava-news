<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * اتصال اختیاری نظرسنجی به یک خبر.
 * کلید خارجی خودش ایندکس news_id را می‌سازد؛ با حذف دائمی خبر، نظرسنجی می‌ماند و فقط اتصالش خالی می‌شود.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('polls', function (Blueprint $table) {
            $table->foreignId('news_id')->nullable()->after('is_active')->constrained('news')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('polls', function (Blueprint $table) {
            $table->dropConstrainedForeignId('news_id');
        });
    }
};
