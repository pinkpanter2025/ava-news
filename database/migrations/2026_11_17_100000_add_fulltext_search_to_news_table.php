<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * جستجوی سریع تیتر و لید با ایندکس FULLTEXT به‌جای LIKE روی ستون JSON (اسکن کامل جدول).
 *
 * چرا ستون «ذخیره‌شده» (STORED): InnoDB روی ستون مجازی ایندکس FULLTEXT نمی‌پذیرد و روی ستون JSON هم نمی‌شود.
 * این ستون‌ها متن فارسی و انگلیسی را کنار هم نگه می‌دارند و با هر تغییر خبر خودکار به‌روز می‌شوند؛ هیچ کدی لازم نیست آن‌ها را بنویسد.
 * توجه: اضافه کردن ستون ذخیره‌شده جدول را یک بار بازسازی می‌کند؛ روی سرور پرداده در ساعت کم‌ترافیک اجرا شود.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE `news`
            ADD COLUMN `search_title` VARCHAR(700) GENERATED ALWAYS AS (CONCAT_WS(' ',
                NULLIF(JSON_UNQUOTE(JSON_EXTRACT(`title`, '$.fa')), 'null'),
                NULLIF(JSON_UNQUOTE(JSON_EXTRACT(`title`, '$.en')), 'null'))) STORED,
            ADD COLUMN `search_lead` TEXT GENERATED ALWAYS AS (CONCAT_WS(' ',
                NULLIF(JSON_UNQUOTE(JSON_EXTRACT(`lead`, '$.fa')), 'null'),
                NULLIF(JSON_UNQUOTE(JSON_EXTRACT(`lead`, '$.en')), 'null'))) STORED,
            ADD FULLTEXT INDEX `news_search_fulltext` (`search_title`, `search_lead`)");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE `news` DROP INDEX `news_search_fulltext`, DROP COLUMN `search_title`, DROP COLUMN `search_lead`');
    }
};
