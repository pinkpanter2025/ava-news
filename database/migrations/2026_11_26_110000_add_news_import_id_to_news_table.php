<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * پیوند خبر به ایمپورت اکسل سازنده‌اش، برای نشان و فیلتر «منبع خبر».
 * خبرهای اکسلِ قبلی تقریباً بازسازی می‌شوند: خبر ساخته‌شده توسط همان کاربر در بازه‌ی اجرای ایمپورت
 * (همان زمان، بدون پیوند به RSS یا بکاپ). اگر دو ایمپورت هم‌زمان باشند، کوچک‌ترین شناسه را می‌گیرد.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('news', function (Blueprint $table): void {
            $table->foreignId('news_import_id')->nullable()->after('rss_item_id')->constrained('news_imports')->nullOnDelete();
        });

        DB::table('news_imports')
            ->whereNotNull('started_at')
            ->whereNotNull('finished_at')
            ->whereNotNull('user_id')
            ->orderBy('id')
            ->get(['id', 'user_id', 'started_at', 'finished_at'])
            ->each(function (object $import): void {
                DB::table('news')
                    ->whereNull('news_import_id')
                    ->whereNull('rss_item_id')
                    ->where('is_auto_generated', false)
                    ->where('author_id', $import->user_id)
                    ->whereBetween('created_at', [$import->started_at, $import->finished_at])
                    ->whereNotIn('id', DB::table('import_map')->where('entity', 'news')->select('target_id'))
                    ->update(['news_import_id' => $import->id]);
            });
    }

    public function down(): void
    {
        Schema::table('news', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('news_import_id');
        });
    }
};
