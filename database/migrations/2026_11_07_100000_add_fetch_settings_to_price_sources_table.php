<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * تنظیمات دریافت خودکار قیمت برای هر منبع (فاز ۵) و ویژگی‌ی روشن/خاموش آن.
 * ویژگی با migration ساخته می‌شود (کلید ناموجود یعنی خاموش؛ ردیف موجود بازنویسی نمی‌شود).
 */
return new class extends Migration
{
    private const FEATURES = [
        'auto_prices' => 'دریافت خودکار قیمت',
        'auto_rss' => 'دریافت خودکار RSS',
        'ai_pipeline' => 'خط تولید هوش مصنوعی',
        'daily_digest' => 'خلاصه‌ی روزانه‌ی خبرنامه',
    ];

    public function up(): void
    {
        Schema::table('price_sources', function (Blueprint $table) {
            // قلمی که این منبع قیمتش را می‌دهد
            $table->foreignId('price_item_id')->nullable()->after('url')->constrained('price_items')->nullOnDelete();
            $table->string('format', 10)->default('json')->after('method'); // json | html
            $table->string('data_path', 500)->nullable()->after('format'); // مسیر نقطه‌ای JSON یا انتخابگر CSS
            $table->decimal('multiplier', 16, 6)->default(1)->after('data_path'); // ضریب تبدیل به تومان
            $table->decimal('max_change_percent', 5, 2)->default(15)->after('multiplier');
            $table->unsignedSmallInteger('consecutive_failures')->default(0)->after('last_error');
        });

        // کلیدهای خودکارسازی فاز ۵ (همه‌ی کارهای صف و زمان‌بند از «مدیریت ویژگی‌ها» خاموش می‌شوند)
        foreach (self::FEATURES as $key => $title) {
            if (! DB::table('features')->where('key', $key)->exists()) {
                DB::table('features')->insert(['key' => $key, 'title' => $title, 'is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        DB::table('features')->whereIn('key', array_keys(self::FEATURES))->delete();

        Schema::table('price_sources', function (Blueprint $table) {
            $table->dropConstrainedForeignId('price_item_id');
            $table->dropColumn(['format', 'data_path', 'multiplier', 'max_change_percent', 'consecutive_failures']);
        });
    }
};
