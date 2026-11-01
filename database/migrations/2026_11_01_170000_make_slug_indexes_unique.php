<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * جدول‌هایی که ستون‌های مجازی slug_fa و slug_en دارند.
     *
     * @var list<string>
     */
    private array $tables = ['news', 'categories', 'pages'];

    /**
     * ایندکس معمولی slug را به یکتا تبدیل می‌کند تا دو مطلب slug تکراری نداشته باشند.
     * مقدار null (زبانی که slug ندارد) در MySQL با قید یکتا مشکلی ایجاد نمی‌کند.
     */
    public function up(): void
    {
        foreach ($this->tables as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropIndex(['slug_fa']);
                $table->dropIndex(['slug_en']);
                $table->unique('slug_fa');
                $table->unique('slug_en');
            });
        }
    }

    /**
     * بازگشت به ایندکس معمولی.
     */
    public function down(): void
    {
        foreach ($this->tables as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropUnique(['slug_fa']);
                $table->dropUnique(['slug_en']);
                $table->index('slug_fa');
                $table->index('slug_en');
            });
        }
    }
};
