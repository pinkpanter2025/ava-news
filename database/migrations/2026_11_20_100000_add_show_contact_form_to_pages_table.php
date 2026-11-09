<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «نمایش فرم تماس زیر این صفحه» برای صفحه‌ی ثابت «تماس با ما».
 * چرا: لینک «تماس با ما» فوتر و منو به صفحه‌ی ثابت می‌رفت که فقط متن داشت؛ فرم فقط در /contact بود و کسی آن را نمی‌دید.
 * صفحه‌هایی که نامکشان تماس است همین حالا روشن می‌شوند؛ بقیه خاموش و از پنل قابل تغییرند.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pages', function (Blueprint $table): void {
            $table->boolean('show_contact_form')->default(false)->after('is_active');
        });

        DB::table('pages')
            ->whereIn('slug_fa', ['تماس-با-ما', 'تماس', 'contact', 'contact-us'])
            ->orWhereIn('slug_en', ['contact', 'contact-us'])
            ->update(['show_contact_form' => true]);
    }

    public function down(): void
    {
        Schema::table('pages', function (Blueprint $table): void {
            $table->dropColumn('show_contact_form');
        });
    }
};
