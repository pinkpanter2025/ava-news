<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * پیش‌نویس خودکار فرم‌های طولانی پنل (خبر، صفحه‌ی ثابت) تا با قطع اینترنت، بستن تب یا پایان نشست مطلبی از دست نرود.
 * هر کاربر برای هر فرم یک پیش‌نویس دارد؛ با ذخیره‌ی نهایی پاک می‌شود و رهاشده‌ها بعد از ۳۰ روز.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('form_drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('form_key', 100); // مثل news:new، news:12، page:3
            $table->longText('data');
            $table->timestamp('saved_at');
            $table->timestamps();

            $table->unique(['user_id', 'form_key']);
            $table->index('saved_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_drafts');
    }
};
