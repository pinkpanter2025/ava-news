<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * روشن/خاموش کردن آیتم منو بدون حذف آن.
 * ایندکس ترکیبی: سایت عمومی آیتم‌های فعال یک منو را به ترتیب می‌خواند.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('sort_order');
            $table->index(['menu_id', 'is_active', 'parent_id'], 'menu_items_menu_active_parent_index');
        });
    }

    public function down(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropIndex('menu_items_menu_active_parent_index');
            $table->dropColumn('is_active');
        });
    }
};
