<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * کلید «نسخه انگلیسی» برای هر خبر؛ پیش‌فرض خاموش.
     * چرا ستون جدا: وجود متن انگلیسی به‌تنهایی یعنی «پیش‌نویس انگلیسی»؛ فقط وقتی کلید روشن است
     * سایت عمومی خبر را در نسخه انگلیسی نشان می‌دهد و فرم، تیتر و متن انگلیسی را اجباری می‌کند.
     */
    public function up(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->boolean('en_enabled')->default(false)->after('is_breaking');
            $table->index(['en_enabled', 'status', 'published_at'], 'news_en_enabled_status_published_index');
        });
    }

    public function down(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->dropIndex('news_en_enabled_status_published_index');
            $table->dropColumn('en_enabled');
        });
    }
};
