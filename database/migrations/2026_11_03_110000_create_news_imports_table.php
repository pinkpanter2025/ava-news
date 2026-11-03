<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * سابقه ایمپورت اکسل اخبار: هر آپلود یک ردیف، با شمارش ردیف‌ها و گزارش ردیف‌های خطادار.
     * چرا جدول: پردازش در صف انجام می‌شود و دبیر باید بعداً نتیجه (شماره ردیف و دلیل خطا) را ببیند.
     */
    public function up(): void
    {
        Schema::create('news_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // آپلودکننده
            $table->string('original_name', 255); // نام فایل آپلودشده (فقط برای نمایش)
            $table->string('path', 255); // مسیر فایل در دیسک خصوصی؛ فایل آپلودی هرگز پاک نمی‌شود
            $table->string('status', 20)->default('queued')->index(); // queued, processing, completed, failed
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('imported_rows')->default(0);
            $table->unsignedInteger('failed_rows')->default(0);
            $table->json('errors')->nullable(); // فهرست {row, message} ردیف‌های خطادار
            $table->text('error_message')->nullable(); // خطای کلی (مثلاً فایل خراب)
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('news_imports');
    }
};
