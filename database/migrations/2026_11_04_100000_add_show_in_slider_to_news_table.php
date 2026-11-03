<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * «نمایش در اسلایدر» به‌صورت قصد دبیر روی خود خبر نگه‌داری می‌شود.
     * چرا ستون: خبر پیش‌نویس یا زمان‌بندی‌شده هنوز اسلاید ندارد، ولی تیک باید بماند تا هنگام انتشار خودکار وارد اسلایدر شود.
     */
    public function up(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->boolean('show_in_slider')->default(false)->after('is_breaking');
        });

        // خبرهایی که همین حالا اسلاید فعال دارند، تیک روشن بگیرند (فقط مقدار ستون تازه پر می‌شود؛ داده‌ای پاک نمی‌شود)
        DB::table('news')
            ->whereIn('id', DB::table('slider_items')->where(fn ($q) => $q->whereNull('active_until')->orWhere('active_until', '>', now()))->select('news_id'))
            ->update(['show_in_slider' => true]);
    }

    public function down(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->dropColumn('show_in_slider');
        });
    }
};
