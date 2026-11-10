<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * زمان آخرین «ویرایش محتوایی» خبر منتشرشده (تیتر، روتیتر، لید، متن، تصویر شاخص) + ویژگی «زمان به‌روزرسانی خبر».
 *
 * چرا ستون جدا: updated_at با هر تغییر (حتی شمارنده‌ی بازدید یا تغییر وضعیت) عوض می‌شود و برای «به‌روزرسانی: …» در صفحه‌ی خبر
 * و dateModified در اسکیما درست نیست. ستون جدید فقط NewsObserver و فقط برای ویرایش محتوایی خبرِ از‌قبل‌منتشرشده می‌نویسد.
 *
 * پر کردن اولیه (فقط خبر منتشرشده‌ای که بیش از ۱۰ دقیقه بعد از انتشار ویرایش محتوایی شده): از تاریخچه‌ی نسخه‌ها (revisions)،
 * و برای خبر واردشده از بکاپ از زمان ویرایش منبع (updated_at ورود). ویژگی پیش‌فرض روشن است؛ انتخاب قبلی مدیر بازنویسی نمی‌شود.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->timestamp('content_updated_at')->nullable()->after('published_at');
        });

        DB::statement("UPDATE news n SET n.content_updated_at = (
            SELECT MAX(r.created_at) FROM revisions r
            WHERE r.news_id = n.id
              AND JSON_OVERLAPS(JSON_EXTRACT(r.data, '$._changed'), JSON_ARRAY('title', 'kicker', 'lead', 'body'))
              AND r.created_at > DATE_ADD(n.published_at, INTERVAL 10 MINUTE)
        ) WHERE n.status = 'published' AND n.published_at IS NOT NULL");

        DB::statement("UPDATE news n JOIN import_map m ON m.entity = 'news' AND m.target_id = n.id AND m.created = 1
            SET n.content_updated_at = n.updated_at
            WHERE n.content_updated_at IS NULL AND n.status = 'published' AND n.published_at IS NOT NULL
              AND n.updated_at > DATE_ADD(n.published_at, INTERVAL 10 MINUTE)");

        if (! DB::table('features')->where('key', 'news_updated_at')->exists()) {
            DB::table('features')->insert(['key' => 'news_updated_at', 'title' => 'نمایش زمان به‌روزرسانی خبر', 'is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('features')->where('key', 'news_updated_at')->delete();

        Schema::table('news', function (Blueprint $table) {
            $table->dropColumn('content_updated_at');
        });
    }
};
