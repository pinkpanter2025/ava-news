<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «متن خام منبع – نیاز به بازنویسی»: خبر RSS که هنوز با هوش مصنوعی واقعی بازنویسی نشده و فقط متن اصلی منبع را دارد.
 * چرا قید CHECK در دیتابیس: قفل انتشار نباید به هیچ مسیر کدی (عملیات گروهی، ایمپورت، زمان‌بند) وابسته باشد؛
 * حتی دستور مستقیم SQL هم نمی‌تواند چنین خبری را منتشر یا زمان‌بندی کند. (MySQL 8.0.16 به بالا CHECK را اعمال می‌کند.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('news', function (Blueprint $table): void {
            $table->boolean('is_raw_source')->default(false)->after('is_auto_generated')->index();
        });

        DB::statement("ALTER TABLE news ADD CONSTRAINT news_raw_source_never_live CHECK (NOT (is_raw_source = 1 AND status IN ('published', 'scheduled')))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE news DROP CHECK news_raw_source_never_live');

        Schema::table('news', function (Blueprint $table): void {
            $table->dropColumn('is_raw_source');
        });
    }
};
